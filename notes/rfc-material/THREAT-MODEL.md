# Threat model

Classic mode isolates requests by process: a request that crashes, exhausts
memory or runs away affects its own child only, and a child never serves two
requests at the same time. Worker mode and async worker mode trade part of that
isolation for speed. This page says what changes.

## Worker mode (one request at a time per child)

- A request can leave state behind for the next one: statics, globals, objects held
  by the worker script, connections. The engine resets superglobals, ini settings,
  output state and the state of the bundled extensions (see
  [EXTENSION-STATUS.md](EXTENSION-STATUS.md)); application state is the application's job.
  Data of one user reaching another through a singleton is the main risk, and
  the same risk exists in every long-running PHP runtime.
- A fatal error ends the child, as in classic mode, and a new one is started.

## Async worker mode (`worker.concurrency` > 1)

Everything above, and these, because requests share one process:

| A request can | Effect on the others of the same child |
|---|---|
| use CPU for a long time | They stop making progress: requests are not preempted. |
| allocate a lot of memory | `memory_limit` is counted for the child, so a peer can hit it. |
| crash (fatal, segfault, out of memory) | All requests in flight in that child end. |
| call `exit()`, `die()` | Ends that request only. |
| set process-wide state (`setlocale`, `putenv`, `umask`, `assert_options`, tick functions, signals) | Visible to the others while they overlap. `chdir` is kept per request. |
| define a function, class or constant | Visible to all, and a second definition is an error. |

Requests do not see each other's `$_GET`, `$_POST`, `$_COOKIE`, `$_SERVER`, body,
output, headers, ini changes, error handlers or shutdown functions; this is
exercised by `sapi/fpm/tests/worker-async-isolation.phpt`.

## Threads (`worker.threads` > 1, ZTS only)

Everything above for async mode that concerns a crash or exhausted CPU applies to
the whole child, now across threads. Threads isolate PHP's own state (see
[ISOLATION.md](ISOLATION.md)); they do not isolate memory.

| A request can | Effect on the other threads of the same child |
|---|---|
| use CPU for a long time | The other threads run on other cores, and the thread's own fibers stall. They still share the helper thread pool (`worker.max_helper_threads`, default 4), so a thread's blocking name lookups and file jobs queue behind the others', and an opcache restart needs every thread to end its script (a boot of the application per thread, in every child). A thread stuck in a lock of the process (`flock()` on a shared file) holds only itself. |
| crash (segfault, abort, out of memory of the process) | Every thread ends. |
| hit a PHP fatal error or exceed `max_execution_time` | Only its thread's script ends; it is restarted and logged. |
| call `exit()`, `die()` | Ends that request only. |
| call `setlocale()` or `putenv()` | Process wide and not memory safe: C libraries read the locale and the environment without a lock, so another thread can crash or read freed memory; the locale is also reset to "C" at the end of a request that changed it. Do not call them with threads. |
| call `umask()`, `chdir()` at the C level, `proc_open()` without `cwd`, close or replace a file descriptor, change signals | Visible to every thread; `chdir()` of PHP is per thread, but a process started without `cwd` runs in the real directory. |
| overrun `request_terminate_timeout` | With `worker.concurrency` 1 the master kills the child: all threads' requests end. With a higher concurrency a waiting request ends alone and a busy one is limited by `max_execution_time` only. |

Memory safety is the property that matters: a bug in an extension that is not
thread safe can corrupt another thread's data. Only use ZTS extensions with threads.

## When this is acceptable

- One application, one trust domain, where all requests run the same code you
  wrote. The risks above are then about bugs, not attackers.
- Not acceptable: hosting code of different customers in one pool, as shared
  hosting does. Use classic mode with a pool per user.

## Other limits

- Requests in flight are bounded by `worker.concurrency`; a connection that stays silent is
  closed after 5 seconds if it has sent nothing, and the listen backlog applies as
  before.
- `request_terminate_timeout` ends a request that waits; it cannot interrupt one
  that never gives way.
