The IO hooks API: what it is, how a provider and a call site use it, who owns a wait.
Rewritten 2026-12-14 for the API of php/php-src pull request 23997 as lifted into
`topic/io-hook` and extended by `topic/io-additions` (the earlier `php_io_wait()` handler
design is not described here; it is kept on the `archive/own-hook-*` branches). The
authoritative text is the header comments of `main/php_io_hooks.h`, `main/php_deadline.h`,
`main/php_io_hooks_ext.h` and `main/php_offload.h`; this page explains them and says which
parts are the pull request's and which are ours (`PR23997-COMPARISON.md`).

PHP waits on IO in many places: reading a socket, a query to the database, a `sleep()`. A
provider lets whoever runs PHP (a SAPI, an event loop, an embedding application) take over those
waits. While one request waits, the runtime may run another. The code that waits does not
change, and with no provider installed it behaves as before.

FPM async worker mode is one provider: the scheduler in `main/php_scheduler.c`
(`REQUEST-CONTEXT.md`, "The scheduler"), which any SAPI can reuse. The test providers of
`ext/zend_test` (`io_hooks.c`, `io_additions.c`) are two more.

## The model

A call that would wait describes the wait as a `php_io_op` and calls `php_io_run()` (usually
through a wrapper). Each operation has a type, a descriptor or arguments, and an **absolute
deadline**.

| Operation | Wrapper | Notes |
|---|---|---|
| Poll | `php_io_poll()`, `_ex` | readiness of one descriptor: revents, `0` on timeout, `-1` on error |
| Timer | `php_io_sleep(dl, &interrupted)` | FAILURE when cancelled |
| Read, Write | `php_io_read()`, `php_io_write()` (`_at` with an offset) | files and pipes |
| Recv, Send | `php_io_recv()`, `php_io_send()`, `php_io_recvfrom()`, `php_io_sendto()` (`_ex`) | sockets |
| Accept, Connect | `php_io_accept()`, `php_io_connect()` (`_ex`) | |
| GetAddrInfo, GetNameInfo | `php_io_getaddrinfo()`, `php_io_getnameinfo()` | a numeric host never reaches the provider |
| Fsync | `php_io_fsync()` | |
| WaitPid, SigWait | `php_io_waitpid()`, `php_io_sigwait()` (POSIX) | |
| Any | `php_io_op_any()` with `php_io_run()` | several Poll and Timer members; data operations are never members |

- **Deadlines** (`php_deadline`): absolute `zend_hrtime()` nanoseconds. Infinite is `(zend_hrtime_t)-1`;
  non-blocking is `hrtime == 0` (one readiness check; the provider must answer at once).
  Helpers: `php_deadline_init*()`, `php_io_deadline_from_ms/_from_ns/_from_timeval/_infinite()`,
  `php_io_deadline_remaining()`.
- **Without a provider** the core does what the replaced code did: the syscall first, then a wait on
  its own poll queue until the deadline, then the syscall again. In this tree the core makes no
  descriptor non-blocking by itself; a converted call site may change behaviour only while
  `php_io_hooks_active()` or `php_io_can_yield()` is true (`PR23997-COMPARISON.md`).
- **Streams.** A stream passed to a wrapper is frozen (`PHP_STREAM_FLAG_IN_USE`) for the call;
  another access throws "Concurrent access to a stream". Pass `NULL` for a descriptor no stream
  owns (libpq, ftp). A registrant that is not a stream (an `ext/sockets` socket) passes its handle
  to the `_ex` forms.
- **Results.** The wrappers return like the syscall: `-1`/`NULL`-like with `errno` `ETIMEDOUT`
  (`php_io_poll` returns `0` with `ETIMEDOUT`), `ECANCELED`, `EINTR` or the real errno.

## The provider

```c
typedef struct _php_io_hooks_ops {
    zend_result (*run)(php_io_hooks *hooks, php_io_op *op, php_io_op_result *result); /* may suspend */
    void (*add)(php_io_hooks *, php_io_registration *);     /* optional, with the capability flags */
    void (*remove)(php_io_hooks *, php_io_registration *);
    void (*dtor)(php_io_hooks *);                           /* unregistered or replaced */
} php_io_hooks_ops;
struct _php_io_hooks { const php_io_hooks_ops *ops; uint32_t flags; };  /* embedded first in the provider's struct */
```

- `php_io_hooks_register(hooks)` installs it for this thread; `NULL` uninstalls. It fails when one
  is already installed (no replacement, no chain) and while `add`, `remove` or `dtor` runs.
  `php_io_hooks_current()`, `php_io_hooks_active()` read it. The provider is per thread
  (`FG(io_hooks)`, per thread under ZTS), cleared at request startup and unregistered (its `dtor`
  runs) at request shutdown (`php_io_hooks_request_shutdown()`).
- `run()` is called on the stack of the code that waits. It fills `php_io_op_result`:

  | status | meaning |
  |---|---|
  | `DONE` | the provider performed it: `res` (bytes, fd, revents) and `error` |
  | `READY` | the descriptor is ready; the core performs the syscall |
  | `TIMEOUT`, `INTERRUPTED` | as named |
  | `CANCELLED` | a failure like any other errno |
  | `UNSUPPORTED` | the core does it itself (its syscall or its own poll queue) |

  A `DONE` that cannot be right (bytes above the buffer, GetAddrInfo without a list) is an `Error`
  ("The IO provider completed an operation with an invalid result"). `FAILURE` means an exception
  is pending (below).
- **Capability flags** (`php_io_hooks.flags`): `PHP_IO_HOOKS_F_FILES` (regular-file operations and
  Fsync reach the provider), `F_DIRECT_DATA` (Read, Write, Recv, Send, Connect are submitted without
  trying the syscall first), `F_DIRECT_ACCEPT`, `F_EDGE_REGISTRATIONS`, `F_LEVEL_REGISTRATIONS`
  (`add()`/`remove()` are called for registered pairs). With none set, a data operation reaches
  the provider only after the syscall returned `EAGAIN`, which is how the scheduler uses it.
- **A provider that wakes early** with nothing ready is a wakeup, not a timeout; the caller's
  wrapper waits again until the deadline.
- **Registrations** (`php_io_register_stream()`, `_handle()`, `php_io_unregister()`): a
  (descriptor, event) pair whose waits repeat, level or edge triggered; for a provider with the
  capability. The scheduler uses none.

### Cancellation

A provider that must cut a wait short (the request is aborted, a timeout, the client is gone)
throws and returns `FAILURE` from `run()`; it must use `zend_throw_unwind_exit()` or an
exception, never `zend_bailout()`, which would skip the frame bookkeeping (a stream stays in use,
the resource keeps its extra reference, `php_io_ops_in_flight()` stays raised). The wrapper
returns the syscall's failure value with `errno == ECANCELED` and `EG(exception)` set. A wait
made while an exception is already pending is failed the same way by the core without reaching
the provider, so a cancellation is not lost.

What a call site does: check right after the call (`php_io_failed_by_exception(ret)` of the
additions, or `ret < 0 && errno == ECANCELED && EG(exception)`), before anything changes errno;
release what it holds; return its failure value; **do not retry, do not treat it as a timeout,
raise no warning of its own**. The exception is the report. See `EXTENSION-AUTHORS.md`.

## The additions (ours, `topic/io-additions`)

Nothing here changes a struct or function of the lifted core.

- `php_io_hooks_ext_register(hooks, ext_ops)` / `php_io_hooks_ext_unregister()`: register a
  provider whose `ops` is the first member of a `php_io_hooks_ext_ops`, which adds
  `can_yield(hooks)`, an `owner` label and `ext_flags`.
- `php_io_can_yield()`: per thread; true only when the installed provider was registered through
  `php_io_hooks_ext_register()`, no fiber switch is blocked, and its `can_yield` callback agrees
  (or is NULL). A provider installed plainly reads as "cannot yield". Use it, not
  `php_io_hooks_active()`, to choose a different strategy that only pays when the caller can
  really be parked: a non-blocking client interface, a call on a helper thread, refusing a
  persistent connection.
- `php_io_hooks_owner()`: the label of the installed provider when registered through the
  additions, else NULL. For messages only.
- `php_io_failed_by_exception(result)`: the cancellation test above.
- The helper pool and its siblings (`php_offload_run()`, `php_offload_run_copy()`,
  `php_flock_yielding()`, `php_waitpid_yielding()`, `php_offload_set_max_threads()`; header
  `main/php_offload.h`): for calls that cannot be polled.
- The persistent-connection rule: where `php_io_can_yield()` is true, persistent connections are
  not shared between suspended requests.
- `PHP_IO_HOOKS_EXT_F_PERSISTENT` (a provider that survives the request) is reserved and refused.

## Process wide, per thread

- The provider and the additions' record are per thread. Under ZTS each PHP thread installs its own
  (the scheduler does, in its own thread, while its loop runs). A thread that has none waits as the
  core does.
- The offload pool is process wide, shared by all PHP threads; set its size once, before the PHP
  threads start. Helper threads are detached and are never stopped or joined.
- A thread that is not a request thread (the threads of an extension that runs PHP in a thread of
  its own, ext-parallel being the common one) has no provider; `php_io_can_yield()` is false
  there, so call sites run their blocking versions and nothing is offloaded on its behalf.

## Who owns a wait

A wait starts wherever PHP code happens to be running: in a request's own fiber, in a userland
`Fiber` a request created, in an event loop's callback, in a thread no scheduler knows. This
section says who decides what happens to each.

### 1. One provider per thread

A second `php_io_hooks_register()` fails and changes nothing; a provider registered through the
additions can be named with `php_io_hooks_owner()`. The scheduler's own check: when it finds
another provider installed on the thread it throws an `Error` ("Requests cannot run side by side:
the IO provider is owned by ..., not by the scheduler") from `php_scheduler_handle_request()`, so
a pool with `worker.concurrency` above 1 fails at the first request of the script instead of
running two owners [test: `worker-async-hook-owner.phpt`].

The Scheduler ABI of php-src PR 22561 has the same shape (one scheduler per process, a second
registration is refused) [read from its source, not run]. If it lands, whichever module registers
the ABI scheduler would have to be the one provider too; splitting the two between modules would
have the engine switch a coroutine while the other owner parks a fiber.

### 2. What the scheduler does with each caller

| Where the wait starts | What happens | Test |
|---|---|---|
| a request's own fiber, in a thread with a scheduler | the request is set aside, others run; it continues when its descriptors are ready or its deadline has passed | `scheduler_provider_waits.phpt`, `worker-async-overlap.phpt` |
| a userland `Fiber` created by a request | the same: the chain under the request's fiber is set aside as one unit. The Fiber stays `running` for the engine meanwhile, so another request that calls `resume()` on it gets a `FiberError`. Fibers of one request do not wait side by side | `worker-async-userland-fiber.phpt` |
| an event loop that runs inside a request (Revolt, ReactPHP) | its waits (`stream_select()`, curl, sockets) reach the provider like any other and set the request aside. Only one request per thread can be inside such a loop at a time (`ECOSYSTEM-COMPATIBILITY.md`, measured on the earlier layout) | experiments 1 and 2 there |
| the script outside a request (boot, between two requests, shutdown) | `UNSUPPORTED`: the core waits itself. While the scheduler finishes a response, a wait for `POLLOUT` outside a request fails at once with `ETIMEDOUT` so that a client that does not take the rest of its response is dropped | [no test of a wait at boot]; `scheduler_finish_wait_fails.phpt` for the finish case |
| a thread without a scheduler (ext-parallel, a helper thread) | no provider: the core waits; `php_io_can_yield()` is false | `worker-parallel-thread-io.phpt`, `worker-parallel-offload.phpt` |
| fiber switching is blocked (tick functions, pcntl signal handlers, fiber shutdown) | `UNSUPPORTED`: the core waits; `wait_not_yielding` is told once per request | [no test of a wait there] |
| a request that is being unwound (client gone, `request_terminate_timeout`, script end) | the wait fails with `ECANCELED` and the unwind exception pending, and so does every later wait of that request | `scheduler_abort_not_catchable.phpt`, `scheduler_abort_swallowed.phpt`, `worker-async-client-abort.phpt`, `worker-async-terminate-once.phpt` |
| another provider holds the thread | the scheduler does not start; nothing is overlapped | `worker-async-hook-owner.phpt` |

### 3. A second runtime in the same process

A second runtime cannot take the thread's provider. Its honest choices:

1. Run in a thread that has no scheduler. Waits are the core's there and nothing else is needed.
2. Run on stacks the engine does not know (coroutines with their own stacks, as Swoole and Swow
   have) inside `zend_fiber_switch_block()` / `zend_fiber_switch_unblock()`. The scheduler checks
   `zend_fiber_switch_blocked()` and answers `UNSUPPORTED` instead of switching; the engine uses the
   same switch for tick functions and signal handlers. Without it a wait on such a stack would save
   `EG(current_fiber_context)`, which that runtime does not maintain. Read from the code; not run
   with ext-swoole or ext-swow.
3. Own the provider instead: register its own and not run the FPM scheduler.

Swoole and Swow replace function and stream handlers and switch their own stacks; they do not
call the IO hooks API, so the two do not meet at the provider [unverified].

### 4. What is guaranteed

- Every call site that waits works with no provider at all.
- A thread or context the owner cannot suspend gets the core's wait; it is never suspended by a
  provider that does not own it.
- A wait set aside by the scheduler is resumed on the same stack, with the request's engine state
  (including `EG(active_fiber)` and the VM stack of a userland Fiber) as it left it.
- One provider per thread at a time; a second registration fails.

### 5. What is not guaranteed

- That an application is safe for overlapping requests, or that a library that keeps process wide
  state (a `{main}` suspension, a connection, a loop) behaves with two requests inside it. Revolt
  and Amp do not: a second request that suspends while another is inside the loop fails with an
  `Error`.
- That a loop leaves nothing behind. Callbacks registered by one request run in the next one that
  waits.
- That a waiting request is not made to run other requests' work by the engine: the garbage
  collector and its roots are shared by the requests of a thread.

## What it does not do

It does not preempt CPU-bound code, and it does not make an application safe for overlapping
requests. It turns waiting into a place where another request can run. The userland `Io\Hooks`
API, the Ring and the pull request's other userland classes are not part of this tree
(`PR23997-COMPARISON.md`).
