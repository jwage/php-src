# The IO wait hook

PHP waits on IO in many places: reading a socket, a query to the database, a
`sleep()`. The hook lets whoever runs PHP (a SAPI, an event loop, an embedding
application) take over those waits. While one request waits, the runtime may
run another. The code that waits does not change.

FPM async worker mode is one runtime that uses it: its handler is
`php_scheduler_io_wait()` of the neutral scheduler in `main/php_scheduler.c`
(REQUEST-CONTEXT.md, "The scheduler"), which any SAPI can reuse instead of writing
its own. `reactphp-experiment/`
shows another, an event loop, with a 100-line extension.

## The contract

```c
typedef int (*php_io_wait_func)(struct pollfd *fds, unsigned int nfds, int timeout_ms);
extern PHPAPI php_io_wait_func php_io_wait_handler;   /* NULL by default */
```

A runtime installs a handler with `php_io_wait_set_handler()`. The semantics are those of `poll()`:

| argument / result | meaning |
|---|---|
| `fds`, `nfds` | descriptors to wait for and the events wanted (`POLLIN`, `POLLOUT`). `nfds == 0` is a plain sleep. |
| `timeout_ms` | `< 0` waits without limit, `0` does not wait. |
| return value | number of descriptors with events (their `revents` set), `0` on timeout, `-1` on error. |

Rules for a handler:

- It is called on the stack of the code that waits, in the request's own
  context. To let another request run it suspends that context (a fiber, or
  another stack) and returns when the descriptors are ready or the timeout has
  passed. Returning early with `0` is allowed; callers loop until their own
  deadline.
- It must leave the engine in a state where another request can run, and
  restore the state of the waiting request before it returns. In FPM this is
  `php_request_context_suspend()` and `php_request_context_resume()`
  (see REQUEST-CONTEXT.md and ISOLATION.md).
- Outside a context it can suspend (the main program, a thread that is not a
  request), it should do what `poll()` does.
- It may be called from any place listed below, many times per request.

Helpers for code that waits:

- `php_io_wait(fd, events, timeout_ms)`: one descriptor; uses the handler, or
  `poll()` when there is none.
- `php_pollfd_for_yielding(fd, events, tv)`: the same with a `timeval`.
- `php_io_wait_can_yield()`: true when a handler is set and the calling thread can
  give way (see "Threads that are not request threads"). Code uses it to choose a
  non-blocking client interface when waiting is worth it.
- `php_offload_run(fn, arg)`: for calls that cannot be polled (name lookups,
  `pclose`, writes to a pipe). `php_offload_run_copy()` is the same for a call
  that may wait a long time: it works on a copy of its arguments, so tearing the
  request down never waits for the thread. `flock` and `waitpid` poll with a
  pause through the hook and use no thread. Runs `fn` on a helper thread while the
  request is suspended, and directly when no handler is set.

## Where PHP uses it

| Code | Uses |
|---|---|
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | handler with `nfds == 0` |
| `stream_select` | handler |
| TCP, UDP, UNIX and TLS stream sockets (read, write, connect, handshake) | `php_pollfd_for_yielding` |
| pipes and other non-seekable descriptors (`proc_open`, `popen`) | `php_io_wait`; writes via `php_offload_run` |
| curl (`curl_exec`, `curl_multi_select`) | handler, with libcurl's descriptor set |
| pgsql, pdo_pgsql | `php_io_wait` around libpq's non-blocking calls |
| ext/sockets, ext/ftp | `php_io_wait` |
| FastCGI request reading and response writing | `php_io_wait` |
| name lookups, `pclose`, pipe writes | `php_offload_run` / `php_offload_run_copy` |
| `flock`, `proc_close`, `exec` waits | `php_flock_yielding`, `php_waitpid_yielding` (poll with a pause) |

What does not use it (it blocks the whole process): CPU work, `include` of an
uncompiled file, ldap, snmp, odbc, oci8, imap, sqlite, memcached and other
libraries that do their own IO, and `socket_select`. BLOCKING-IO.md has the full
list and what to do about each.

## Writing a runtime

1. Decide what a "request" is for your runtime: a fiber, a coroutine, another
   thread's stack.
2. Install the handler with `php_io_wait_set_handler()`. In it: if not inside a request context, call
   `poll()`; otherwise register the descriptors and timeout with your event
   loop, suspend the context, and return the events when the loop resumes it.
3. Separate per-request engine state: one `php_request_context` per request in
   flight (see REQUEST-CONTEXT.md and EXTENSION-AUTHORS.md). Without that,
   overlapping requests see each other's globals, ini settings and extension
   state.
4. Keep applications honest: request data must not live in statics, globals or
   shared singletons while another request can run.

`reactphp-experiment/` is a complete small example: `reactio.c` is the handler
(about 100 lines), `scheduler.php` is the part that talks to ReactPHP.

## Process wide, shared by all threads

The embedder contract, for ZTS builds with several PHP threads:

- `php_io_wait_handler` is one pointer for the process. Install it once, before
  the PHP threads start, with `php_io_wait_set_handler()`. A debug ZTS build
  asserts when another thread installs a different one.
- The handler is called from any PHP thread. It must be safe to call from all of
  them and must find the calling thread's own scheduler itself, for example through
  a thread-local pointer; it is given no context argument.
- The offload helper pool (`php_offload_run()`, `php_offload_set_max_threads()`) is
  process wide too, shared by all threads. Set its size once, before the PHP
  threads start. `flock` and `waitpid` poll through the hook and hold no helper
  thread.

## Threads that are not request threads

The handler is one pointer for the process, so it is also called by PHP threads
that the runtime knows nothing about: the threads of an extension that runs PHP
code in a thread of its own (ext-parallel is the common one, see BLOCKING-IO.md),
or any helper that calls `sleep()`, curl or a socket function from its own
engine. Such a thread has no scheduler and no request to suspend. The rules:

- The handler must behave as `poll()` for a thread it has no context for. The
  scheduler's `php_scheduler_io_wait()` does: its state is thread local, a thread
  without a scheduler has none.
- `php_io_wait_can_yield()` is per thread. It asks an optional query, installed
  once with `php_io_wait_set_can_yield_query()` (any thread may install it, it is
  the same function each time); without a query it is true for every thread while a
  handler is installed, as it was. The scheduler installs a query that is true for
  the threads that have a scheduler (`php_scheduler_init()` was called in them).
  An embedder with its own handler that cannot tell a request thread from a foreign
  one has to install a query of its own, otherwise a foreign thread is offered a
  helper thread of the pool (`php_offload_run()` would suspend a caller that cannot
  be suspended, and runs the call on the pool instead of the caller) and a library
  is put into non-blocking mode for nothing.
- Code that calls the handler directly (`sleep`, `stream_select`, curl) does not need
  the query; code that decides between a blocking and a yielding strategy, or that
  uses `php_offload_run()`, `php_flock_yielding()` or `php_waitpid_yielding()`,
  goes through `php_io_wait_can_yield()` and gets the plain blocking call in a
  foreign thread.
- Installing the same handler again is not a write. A runtime that installs the
  handler itself while its loop runs must not take it away again under ZTS: another
  thread may be about to call it (the scheduler leaves it installed under ZTS).

## What the hook does not do

It does not preempt CPU-bound code, and it does not make an application safe
for overlapping requests. It only turns waiting into a place where another
request can run.
