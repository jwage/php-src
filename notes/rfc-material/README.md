# PHP-FPM worker mode and async worker mode

Status: work in progress on a development branch. Everything here describes what
the code on this branch does; items marked *(not verified)* have not been tested.

## The problem

With classic mode one child handles one request at a time. While the request
waits for a database, an HTTP API, a DNS server or a slow client, the child sits
idle but still holds all of its memory. To serve more requests that spend most of
their time waiting you need more children, and so more memory and more servers.
Runtimes with non-blocking IO serve many such requests from one process.

Existing ways to get that in PHP (Swoole, RoadRunner, ReactPHP, AMPHP,
FrankenPHP worker mode) ask you to change the application, the stack or the
deployment. The goal of this work is a path that keeps nginx or Apache in front
of PHP-FPM, keeps the application, and gets there by configuration.

## Three modes (and threads)

| Mode | Pool configuration | What it does |
|---|---|---|
| Classic | nothing | Unchanged PHP-FPM. Every request starts and ends PHP's request cycle. WordPress, Drupal and any other application stay here. |
| Worker | `worker.script = /path/worker-app.php` | The script boots once per child and loops on `php_worker_handle_request()`. Request state is reset between requests. The same idea as FrankenPHP's worker mode. |
| Async worker | `worker.script` and `worker.concurrency = N` | One child runs up to N requests at the same time, each in a fiber. When a request waits for IO the child runs another one. "Async" means only that waiting overlaps: application code stays synchronous. |

On a thread safe (ZTS) build a worker or async worker pool can also set
`worker.threads = N`: each child then runs N PHP threads, each with its own
booted copy of the worker script (see "Threads" below).

## Worker script

```php
<?php
// boot once: build the framework kernel, open nothing request-specific
$kernel = new Kernel('prod', false);

while (php_worker_handle_request(function () use ($kernel) {
    // runs once per request, $_SERVER, $_GET, php://input ... are that request's
    $kernel->handle(Request::createFromGlobals())->send();
})) {
    // between requests: reset what your application keeps (kernel->reset())
}
```

`php_worker_handle_request()` returns `false` when the child must stop (shutdown,
`pm.max_requests`), so the loop ends.

## Pool settings

```ini
[www]
pm = static
pm.max_children = 8
worker.script = /var/www/app/worker-app.php
worker.concurrency = 16     ; omit for one request at a time
worker.max_helper_threads = 4  ; helper threads for calls that cannot be polled (default 4, at most 64)
worker.threads = 4          ; ZTS builds only: PHP threads per child (default 1)
worker.blocking_warning_ms = 200 ; log a request that runs this long without waiting while others wait (default 0, off)
```

Capacity is `pm.max_children x worker.threads x worker.concurrency` requests at once.

## Threads (`worker.threads`, ZTS builds only)

With `worker.threads = N` (default 1, at most 1024) every child starts N PHP
threads after the fork. Each thread runs `worker.script` on its own: it boots its
own application and loops on `php_worker_handle_request()`. With
`worker.concurrency = M` every thread also runs up to M fibers, so a child holds
N x M requests. `worker.threads` needs `worker.script`. On a build without
thread safety (NTS) a value above 1 is refused at startup, and so is a build
without `max_execution_timers`, which `max_execution_time` needs to be per thread.

How it works: every thread accepts on the pool's listening socket and the kernel
gives each connection to one of them. The thread that started the others only
waits for them. A signal from the master (graceful stop, reload) is taken by
whichever thread the kernel picks; it sets the flag every thread checks. A stopping
thread notices it within 500 ms, by the receive timeout of the listening socket
(plain threads) or the poll timeout (with `worker.concurrency`). `pm.max_requests`
counts the requests of all threads, at the end of each request, and whichever thread
counts the last one sets the flag. Every thread then stops accepting, finishes what it
has, and ends, and the child ends when the last one has. The count is a lower bound for
the work done: the requests already in flight (up to threads x concurrency - 1) and a
connection a thread had already accepted when the flag was set still run, so a child
serves a bit more than `pm.max_requests`. While one thread finishes a long request
the child runs with the others ended: with `pm = static` the pool is short of
capacity for that long, in all children that reached the limit about together.

A thread whose script ends or dies from a fatal error starts its script again, and
logs it; the other threads keep serving. A script that ends less than a second after
it started has a quick death. One that never served a request waits until a second
has passed since its start. Any quick death, whatever the script served, is paced
too: the second one in a row waits 0.1 s, each next one twice as long as the one
before, at most 1 s; a script that lived a second or more starts at once. So a
request that kills the script costs at most one boot a second per thread. If the
request that runs the script cannot even be started (an extension fails), the
thread logs it, cleans up and tries again after a pause; five failures in a row end
the child, which the master replaces. A thread whose script ends while the child is
stopping does not boot the application again. A crash (a segmentation fault, running
out of memory, `exit` of the process) ends the whole child.

Each thread runs on a stack of 8 MiB, or of the soft `RLIMIT_STACK` of the process when
that is finite and larger. The platform default would be 8 MiB with glibc but only
128 KiB with musl (Alpine), too little for deep recursion in the compiler, `preg`,
`unserialize` or `json_decode`.

The pool's `php_value`, `php_admin_value`, `php_flag`, `php_admin_flag` and its
`disable_functions` are applied to every thread when it starts, before the worker
script runs, with the same meaning as without threads: `php_admin_*` values are
locked against `ini_set()`, `php_value` ones are defaults a request may change. Only
`extension=` as a pool setting is refused with threads (a module is loaded once for the
process, into the tables of the thread that loads it): load extensions in `php.ini`.
A thread that an extension starts (ext-parallel's runtimes) gets the same settings when
its request starts, with or without `worker.threads`, so it cannot run outside
`open_basedir` or call a disabled function.

When to use what:

| You want | Use |
|---|---|
| isolation between requests, no sharing | more processes (`pm.max_children`) |
| requests that wait on IO to overlap, little memory | fibers (`worker.concurrency`) |
| CPU-bound requests to run in parallel inside one process, one opcache, one copy of the loaded code and booted-app memory shared as much as ZTS allows | threads (`worker.threads`), usually with a few fibers each |

Limits: `request_terminate_timeout` is enforced by the master with `worker.concurrency`
at 1 (the default), whatever `worker.threads` is: it kills the child when the oldest
request in flight of any thread is overdue, so it ends every thread's requests, and the
log line names that request. With `worker.concurrency` above 1 the master does not
enforce it, as without threads: each thread ends an overdue request that is waiting
(see FAQ.md) and a request that is busy running PHP code is only limited by
`max_execution_time`. `request_slowlog_timeout` is not available with threads (it
reads the child with ptrace and cannot tell the threads apart; a warning is logged
at startup). The status page and the scoreboard keep one record per child: it is
`Idle` only when no thread is serving and otherwise shows the oldest request in
flight (with `worker.concurrency` above 1 the start time is that of the thread's
current busy period, not of its oldest request, so on the status page `duration` can be
longer than any one request, and `pm = dynamic` and `ondemand` judge whole children:
a child is idle only when no thread has a request, so at 1/N load every child counts as
busy, `pm.min_spare_servers` is never reached and `pm.max_spare_servers` never ends a
child with a trickle of requests). The access log uses each request's own data.
`catch_workers_output` text a script writes while it has no request is not tied to a
thread, and the marker that ends a request's output can split another thread's line
(only the decoration is affected). The working directory (`chdir()`, relative paths) of
PHP code is per thread under ZTS, but `proc_open()` without `cwd` starts the process in
the real working directory of the process (use `cwd`), the `chdir =` pool setting is a
real `chdir()` that PHP's own directory only sees once the script has set its own, and
`umask`, signals and open file descriptors are shared by all threads. The locale
(`setlocale()`) and the environment (`putenv()`) are process wide and not memory safe
with threads: C libraries (curl, intl, gd, iconv) read them without a lock, so a change in
one thread can crash or corrupt another thread, and a request that changed the locale
resets it to "C" at its end under the other threads' feet. Do not call them in a pool with
threads. There is no fix that is both small and safe: a locale of each thread
would need `newlocale()` and `uselocale()` in `setlocale()`, in the reset at the end of a
request and in every library that reads the locale, the environment has no per-thread form,
and refusing the two functions would break applications that set the locale once at boot.
So they are documented, not changed; use locale independent code (`intl`'s formatters take
a locale argument) instead of `setlocale()` in a pool with threads. A process started with `proc_open()`, `popen()` or `pcntl_fork()` from a thread is
safe to use (the locks of the child are released in it).

Every thread accepts on the same socket and `poll()` is not exclusive, so with
`worker.concurrency` above 1 a connection wakes every thread of every child (up to
`pm.max_children x worker.threads`), and one takes it; the others get EAGAIN. That costs
CPU at a high rate of short requests, more with more threads. See [ISOLATION.md](ISOLATION.md) and [THREAT-MODEL.md](THREAT-MODEL.md).

## What this does not change

- Applications that define functions, classes or constants at the top of the
  request script cannot run in a worker (the second request would redefine
  them). Keep those in classic mode.
- In async mode all requests of a child share one process: static properties,
  singletons, `define()`d constants, globals and the compiled classes are shared.
  An application must keep request data out of them, as framework workers
  already require. See [ISOLATION.md](ISOLATION.md).
- PHP code never yields in the middle of a computation: a CPU-bound request
  slows the others of its child. See [BLOCKING-IO.md](BLOCKING-IO.md) for what
  yields and what still blocks.
- One crash (fatal error, out of memory, segfault) ends every request in flight
  in that child.

## Where the code lives

| Part | Files | Knows |
|---|---|---|
| IO provider API and helper pool | `main/php_network.h`, `main/network.c`, `main/php_offload.h`, `main/offload.c` | nothing about requests |
| Request state registry and contexts | `main/php_request_context.{c,h}`, one entry per module | what a request is, not who runs it |
| Worker lifecycle (begin, end, abort, counters) | `main/php_worker.{c,h}` | no FastCGI, no fibers |
| Scheduler: fibers, run queue, park and resume on an fd or deadline, the handler behind the hook, per thread | `main/php_scheduler.{c,h}` | no FastCGI, no process manager; the SAPI supplies `php_scheduler_ops` |
| FPM: accept loop, slots' FastCGI connections, scoreboard, pool settings, access log, threads, `php_worker_handle_request()` | `sapi/fpm/fpm/fpm_worker.c`, `fpm_main.c`, `main/fastcgi.c` | everything FPM |

A SAPI other than FPM can reuse the first four (REQUEST-CONTEXT.md, "Porting a
SAPI" and "The scheduler").

## Documents

- [BLOCKING-IO.md](BLOCKING-IO.md) - every kind of wait: does it yield?
- [ISOLATION.md](ISOLATION.md) - what is separate per request, what is shared.
- [MIGRATING.md](MIGRATING.md) - from classic to worker to async worker.
- [FAQ.md](FAQ.md) - questions people ask.
- [EXTENSION-STATUS.md](EXTENSION-STATUS.md) - review of every bundled extension.
- [EXTENSION-AUTHORS.md](EXTENSION-AUTHORS.md) - making an extension work here.
- [THREAT-MODEL.md](THREAT-MODEL.md) - what a request can do to the others.

Benchmarks against classic mode, FrankenPHP and ReactPHP: [BENCHMARKS.md](BENCHMARKS.md).

The hook that makes the waiting possible, for anyone writing a runtime: [IO-HOOK.md](IO-HOOK.md).
