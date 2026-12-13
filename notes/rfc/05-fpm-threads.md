# Piece 5: `worker.threads`, several PHP threads per FPM child (ZTS only)

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/fpm-threads`
(about +2,590/-43 on top of `topic/fpm-worker` in 43 files; `fpm_worker.c` +409 lines,
`fpm_request.c` +278; 21 `worker-threads-*.phpt` files).

Tags: **[verified: where]** read at the named source (re-check before posting);
**[code]** true of the branch tip; **[test: name]** backed by a test in the branch;
**PENDING** not final. Claims about other projects that are not **[verified]** are not in
the body.

## Kind of proposal

An RFC, voted separately from piece 4 (independent parts get their own primary vote, as in
earlier multi-part RFCs [verified: working notes' reading of the URI follow-up RFC]). It adds
one pool directive and a thread model to FPM, needs a ZTS build, and has the most
documented limits of the series. If maintainers prefer, it can be a section of RFC 04 with
a secondary vote; decide with the user.

# PHP RFC: `worker.threads` for PHP-FPM worker mode

* Version: 0.1
* Date: <YYYY-MM-DD>
* Author: <real name>
* Status: Draft
* First Published at: https://wiki.php.net/rfc/<slug>
* Implementation: <PR URL> (depends on piece 4)
* Discussion thread / Voting thread: <added when known>

## Introduction

On a thread-safe (ZTS) build, a worker pool can run several PHP threads in each child:

```ini
[www]
worker.script      = /var/www/app/worker-app.php
worker.threads     = 4       ; PHP threads per child (default 1, at most 1024)
worker.concurrency = 8       ; optional: fibers per thread
```

Each thread runs the worker script on its own: it boots its own copy of the application and
loops on `php_worker_handle_request()`. A child then holds `threads x concurrency` requests.
All threads accept on the pool's listening socket. Without ZTS, a value above 1 is a startup
error. The default of 1 changes nothing.

### Motivation

Fibers overlap waiting but run one thread of PHP code at a time. Threads let CPU-bound
requests run in parallel inside one process, sharing one opcache and the code loaded by the
engine, instead of one process per core. Whether this pays against more processes depends on
the workload; it is not measured here (**PENDING**: needs a CPU-bound workload; see
Performance).

### Non-goals

- No parallel execution API for userland (no threads, channels or futures in PHP code).
- No memory safety for extensions that are not thread safe; only ZTS extensions may be used.
- No change for NTS builds or pools without `worker.threads`.

## Proposal

### Behaviour

- **Start and stop.** After `fork()` the child starts N threads, each on a stack of 8 MiB or
  the soft `RLIMIT_STACK` of the process if that is finite and larger (musl's default would
  be 128 KiB). The thread that started the others waits for them. A signal from the master
  sets a flag every thread checks; a stopping thread notices within 500 ms. [test:
  `worker-threads-boot.phpt`, `worker-threads-reload.phpt`, `worker-threads-one.phpt`,
  `worker-threads-shutdown-boot.phpt`]
- **`pm.max_requests`** counts the requests of all threads; the child serves a little more
  than the limit because requests in flight and connections already accepted finish
  [test: `worker-threads-max-requests.phpt`].
- **Script death.** A thread whose script ends or dies from a fatal error starts the script
  again and logs it; the others keep serving. Quick deaths are paced (second one in a row
  waits 0.1 s, doubling, at most 1 s). If the script cannot even be started, the thread logs
  and retries after a pause; five failures in a row end the child [test:
  `worker-threads-fatal-error.phpt`, `worker-threads-restart-pacing.phpt`,
  `worker-threads-start-failure.phpt`]. A crash (segmentation fault, out-of-memory of the
  process) ends every thread.
- **INI.** The pool's `php_value`, `php_admin_value`, `php_flag`, `php_admin_flag` and
  `disable_functions` are applied to every thread before the script runs, with the same
  meaning as without threads. `extension=` as a pool setting is refused with threads (a
  module is loaded once for the process); load extensions in `php.ini` [test:
  `worker-threads-ini.phpt`, `worker-threads-ini-user.phpt`,
  `worker-threads-ini-extension.phpt`, `worker-threads-config.phpt`].
- **`request_terminate_timeout`.** With `worker.concurrency` at 1 it is enforced by the
  master and kills the child when the oldest request of any thread is overdue, so it ends
  every thread's requests, and the log line names that request. With a higher concurrency
  each thread ends an overdue request that is waiting; a busy one is limited only by
  `max_execution_time` [test: `worker-threads-terminate.phpt`,
  `worker-threads-terminate-async.phpt`].
- **`request_slowlog_timeout`** is not supported with threads (it reads the child with
  ptrace and cannot tell threads apart); a warning is logged at startup [test:
  `worker-threads-slowlog.phpt`].
- **Status, scoreboard.** One record per child. It is `Idle` only when no thread is serving
  and otherwise shows the oldest request in flight; `pm = dynamic` and `ondemand` judge whole
  children, so at low load every child counts as busy [code: documented limit]. The access
  log uses each request's own data [test: `worker-threads-access-log.phpt`].
- **Process-wide state.** `setlocale()` and `putenv()` are process wide and not memory safe
  with threads: C libraries read the locale and the environment without a lock, so a change
  in one thread can crash or corrupt another. They are documented, not changed. `umask()`,
  signals and file descriptors are shared. `chdir()` of PHP is per thread, but `proc_open()`
  without `cwd` starts the process in the real working directory. A process started from a
  thread with `proc_open()`, `popen()` or `pcntl_fork()` is safe to use [test:
  `worker-threads-fork.phpt`, `worker-threads-state.phpt`].
- **Thundering herd.** With concurrency above 1 every thread of every child polls the same
  socket, so a connection wakes up to `pm.max_children x worker.threads` pollers and one
  wins; the rest get `EAGAIN`. The cost is not measured.

### Design decisions and rejected alternatives

| Alternative | Why not |
|---|---|
| Per-thread locale via `newlocale()`/`uselocale()` | Would have to touch `setlocale()`, the reset at the end of a request and every library that reads the locale; no small and safe fix. Documented as unsafe |
| Refuse `setlocale()`/`putenv()` with threads | Breaks applications that set the locale once at boot |
| One listening socket per thread | More sockets and a different accept model; not tried |

### Naming, INI settings

`worker.threads`, pool directive, default 1, at most 1024. NAMING in the working notes.

## Backward Incompatible Changes

None for userland or classic pools. A value above 1 on an NTS build is a startup error.
C API: none beyond piece 1 to 3 (the rule that the IO wait handler is installed once before
the threads start is part of piece 1's contract).

## Proposed PHP Version(s)

Same as piece 4, after it.

## Unaffected PHP Versions

Released versions, NTS builds, and pools that do not set `worker.threads` are unaffected.

## RFC Impact

- **Ecosystem:** applications run with N booted copies per child; memory per thread is the
  booted application.
- **Extensions:** only thread-safe extensions. The ZTS static-state review of the FPM and
  engine files lists process-wide state with a reason per entry
  (`notes/tools/check-zts-statics.php`, kept outside the PR, run on the integrated tree: ok on
  NTS and ZTS) [code: working notes' `STATUS.md`].
- **SAPIs:** FPM only.
- **Opcache/JIT:** an opcache restart needs every thread to end its script, so every thread
  boots the application again. JIT: not tested **PENDING**.
- **Platforms:** Linux aarch64 ZTS built and tested. Needs `max_execution_timers` so that
  `max_execution_time` is per thread; a build without it refuses the setting. macOS, BSD:
  not built.
- **Performance:** **PENDING.** No CPU-bound benchmark of threads against processes exists
  yet.
- **Security:** everything in piece 4 applies to the whole child, now across threads.
  Threads isolate PHP's own state; they do not isolate memory. A crash ends every thread; a
  bug in a non-thread-safe extension can corrupt another thread's data. A request that uses
  CPU for long stalls only its own thread's fibers; threads share the helper-thread pool
  (`worker.max_helper_threads`), so lookups queue behind other threads'. Not acceptable for
  mutually untrusted code in one pool.
- **Maintenance:** about 2,590 added lines against piece 4, 22 of 43 files tests.

## Tests, sanitizers

21 `worker-threads-*.phpt` files [test]. Under ThreadSanitizer, on the integrated tree, the
`worker-threads-*` tests ran with 19 passed, 2 skipped and no reports after one IPv6-probe
race was fixed (piece 1) [code: working notes' `STATUS.md`; **PENDING**: re-run on this
branch alone and keep the log]. The `worker-parallel-*` tests fail under ThreadSanitizer at
shutdown (the exit takes 10 s); not diagnosed (see `06-parallel-compat.md`).

## Open Issues

1. `setlocale()` / `putenv()` with threads: documented, not fixed.
2. Scoreboard and process-manager decisions at 1/N load (every child counts as busy).
3. `request_slowlog_timeout` unsupported.
4. Wake-up cost of all threads on one socket: unmeasured.
5. musl and macOS: untested.
6. A benchmark that shows when threads beat processes.

## Future Scope

Per-thread locale if a small safe implementation appears; exclusive wake-up on Linux.

## Voting Choices

Primary: "Add `worker.threads` to FPM worker mode in PHP 8.7 as specified?" Yes/No/Abstain, 2/3
majority; its own vote, after piece 4's.

## Patches and Tests

Branch `topic/fpm-threads` <PR URL>. Tests above. CI matrix **PENDING**.

## References

Working notes: `notes/rfc-material/{README,THREAT-MODEL,ISOLATION}.md`,
`notes/tools/check-zts-statics.php`, `notes/tools/worker-threads-tsan.supp`.

## Changelog

0.1 draft.

---

## Prior discussion and how this differs

- **Threads in PHP.** There is no RFC for threads in PHP that this proposal builds on or
  replaces. An extension that runs PHP in threads exists outside php-src and is the subject
  of piece 6 [verified: it is third party and ZTS only, per the working notes]. This
  proposal uses the engine's existing thread-safe build (ZTS); it adds no userland thread API.
- **Earlier discussion of shared state under concurrency** (True Async threads) is relevant
  to the process-wide state rules above [verified: threads read for the working notes].
- **FrankenPHP and other servers that run PHP in threads** exist; this proposal makes no
  comparison [unverified, intentionally not stated].

## Unverified, do not use

- Any comparison with the thread model of another server [unverified].
- Throughput claims for threads against processes [none exist].
