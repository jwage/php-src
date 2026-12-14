# The IO wait hook

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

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
libraries that do their own IO. BLOCKING-IO.md has the full
list and what to do about each.

## Writing a runtime

1. Decide what a "request" is for your runtime: a fiber, a coroutine, another
   thread's stack.
2. Take the hook with `php_io_wait_claim("your-name", handler, can_yield)`; if it
   returns false another runtime owns it, and yours must not run requests side by
   side (see "Who owns a wait"). In the handler: if not inside a request context,
   call `poll()`; otherwise register the descriptors and timeout with your event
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

## Who owns a wait

There is one hook for the process, and a wait starts wherever PHP code happens to
be running: in a request's own fiber, in a userland `Fiber` a request created, in
an event loop's callback, in a thread that no scheduler knows. This section says
who decides what happens to each of them. The evidence for it, with the commands,
is in ECOSYSTEM-COMPATIBILITY.md; what was not run is marked there.

### 1. One owner of the hook, by name

A runtime that wants to suspend callers takes the hook with
`php_io_wait_claim(owner, handler, can_yield)` and gives it back with
`php_io_wait_release(handler)`. `php_io_wait_owner()` names the holder.

- The claim succeeds when nobody holds the hook, or when the same handler does.
- It returns `false` and changes nothing when another handler is installed. The
  caller then does not run requests side by side and says who holds the hook: the
  scheduler of `main/php_scheduler.c` throws an `Error` from
  `php_worker_handle_request()` ("Requests cannot run side by side: the IO wait hook
  is owned by ..."), so a pool with `worker.concurrency` above 1 fails at the first
  request of the script instead of running with two handlers.
- The `can_yield` query is part of the claim. It belongs to the handler it was
  claimed with and goes away with it.
- `php_io_wait_set_handler()` still works for an embedder that installs one handler
  once at startup. It names nobody, replaces another unnamed handler as before,
  but never takes the hook from an owner that claimed it by name: it raises an
  `E_CORE_WARNING` and returns `false`. `php_io_wait_set_handler(NULL)` clears it.
- Writing `php_io_wait_handler` directly (the extension in `reactphp-experiment/`
  does) bypasses all of this and is not supported next to another owner.

The Scheduler ABI of php-src PR 22561 has the same shape: one scheduler per
process, and a second `zend_async_scheduler_register()` gets a warning naming the
first and returns `false`. If it lands, the module that registers the ABI
scheduler is the owner of the hook too, and its handler suspends through the ABI.
Do not split the two between modules: the engine would switch a coroutine while
the other owner parks a fiber. The PR was not built for this document, so this is
read from its source (`Zend/zend_async_API.c`) and not run.

### 2. What the owner does with each caller

The handler gets no context argument. The scheduler decides from the state of
the calling thread:

| Where the wait starts | What happens | Test |
|---|---|---|
| a request's own fiber, in a thread with a scheduler | the request is set aside, others run; it continues when its descriptors are ready or its timeout has passed | `worker-async-overlap.phpt` |
| a userland `Fiber` (or a Fiber in a Fiber) created by a request | the same: the whole chain under the request's fiber is set aside as one unit, and continues inside the `Fiber`. The Fiber stays `running` for the engine meanwhile, so another request that calls `resume()` on it gets a `FiberError`. Fibers of one request do not wait side by side: the request is the unit | `worker-async-userland-fiber.phpt` |
| an event loop that runs inside a request (Revolt, ReactPHP) | its waits (`stream_select()`, the Poll API, curl) reach the hook like any other and set the request aside. Only one request per thread can be inside such a loop at a time (see ECOSYSTEM-COMPATIBILITY.md) | experiments 1 and 2 there |
| the script outside a request (boot, between two requests, shutdown) | `poll()` | [no test of a wait there] |
| a thread without a scheduler (ext-parallel, a helper thread) | `poll()`; `php_io_wait_can_yield()` is false there | `worker-parallel-*.phpt` |
| fiber switching is blocked (tick functions, pcntl signal handlers, fiber shutdown) | `poll()`; the debug log says so once per request (`wait_not_yielding`) | [no test of a wait there] |
| a request that is being unwound (client gone, `request_terminate_timeout`) | `poll()` | `worker-async-client-abort.phpt`, `worker-async-terminate-once.phpt` (a Fiber parked in a hooked call at that moment: experiment 2 in ECOSYSTEM-COMPATIBILITY.md, no test) |
| another owner holds the hook | the scheduler does not start; nothing is overlapped | `worker-async-hook-owner.phpt`, `ext/zend_test/tests/io_wait_claim.phpt` |

### 3. A second runtime in the same process

A second runtime cannot take the hook. It has three honest choices:

1. Run in a thread that has no scheduler. The hook is `poll()` there and nothing
   else is needed.
2. Run on stacks the engine does not know (coroutines with their own stacks, as
   Swoole and Swow have) inside `zend_fiber_switch_block()` /
   `zend_fiber_switch_unblock()`. The scheduler checks
   `zend_fiber_switch_blocked()` and polls instead of switching; the engine uses the
   same switch for tick functions and signal handlers. Without it a wait on such a
   stack would save `EG(current_fiber_context)`, which that runtime does not
   maintain, and resume the wrong stack. Read from the code
   (`php_scheduler_io_wait()`); not run with ext-swoole or ext-swow.
3. Own the hook instead (claim it), and not run the FPM scheduler.

Swoole and Swow replace function and stream handlers and switch their own stacks;
they do not call `php_io_wait_handler`, so the two do not meet at the hook, they
meet at the process (see above for the stacks) [unverified].

### 4. What is guaranteed

- Every call site that waits has the semantics of `poll()` and works with no
  handler at all. A handler can always answer with `poll()`'s result, and may
  return early with 0.
- A thread or context the owner cannot suspend gets `poll()`; it is never
  suspended by a handler that does not own it.
- A wait set aside by the scheduler is resumed on the same stack, and the request's
  engine state (including `EG(active_fiber)` and the VM stack of a userland Fiber)
  is the one it left.
- One owner at a time: a second claim fails with the owner's name; a release by
  a non-owner does nothing.

### 5. What is not guaranteed

- That an application is safe for overlapping requests, or that a library that
  keeps one process wide state (a `{main}` suspension, a connection, a loop)
  behaves with two requests inside it. Revolt and Amp do not: a second request
  that suspends while another is inside the loop fails with an `Error`.
- That a loop leaves nothing behind. Callbacks registered by one request run in
  the next one that waits (ECOSYSTEM-COMPATIBILITY.md, experiment 2).
- That a waiting request is not made to run other requests' work by the engine:
  the garbage collector and its roots are shared by the requests of a thread.

## What the hook does not do

It does not preempt CPU-bound code, and it does not make an application safe
for overlapping requests. It only turns waiting into a place where another
request can run.
