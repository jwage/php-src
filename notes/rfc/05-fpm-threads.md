# Piece 5: `worker.threads`, several PHP threads per FPM child (ZTS only)

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/fpm-threads`
(+2,625/-51 on top of `topic/fpm-worker` in 44 files; `fpm_worker.c` +409 lines,
`fpm_request.c` +278; 21 `worker-threads-*.phpt` files; the branch also carries two small
`Zend/zend_fibers.c` commits for ThreadSanitizer and the lazy page size, see below).

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
that passed in the run named; **pending** = not done or not known. In the body the same
tags appear inline as [verified: where], [code], [test: name], PENDING. Claims about
another project that are not verified are not in the body; they are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-13. Base `a994c624f0` (php-src master when the work began; later master commits are not merged in).
Branch `topic/fpm-threads` tip 5228502b7c (pushed): `topic/fpm-worker` plus the
`worker.threads` commits plus `fe7ddc82ae` (tell ThreadSanitizer about fiber stack switches)
and `5228502b7c` (lazy fiber page size with relaxed atomics). Integration `fpm-async`
c4758cff73. Per-branch results ran at the earlier tip b2b43d4401, before those two commits.
Not in the pushed tips (local commits, not pushed): `bd23809ffe` (zend_test builds on
Windows without the POSIX-only hook), `62162031a3` (C11 atomics instead of GCC builtins for the
lazy fiber page size, which the pushed patch writes with `__atomic_*`), `5815703a30` (macOS
environment access in `proc_open`). Statements about Windows and macOS rest on reading, not
on a build.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | The branch builds alone on NTS and ZTS and passes: `sapi/fpm/tests` NTS 237 of 237, ZTS 255 of 255; `ext/zend_test` 177 of 178 on both (the failure is the known `system_id_reinitialization`) | verified | per-branch run 2026-12-13, debug builds |
| 2 | On c4758cff73: `sapi/fpm/tests` as a normal user ZTS 245 pass / 0 fail / 39 skip; `Zend/tests/fibers` ZTS 122 of 122 | verified | fresh debug build 2026-12-13 |
| 3 | A value of `worker.threads` above 1 on NTS is a startup error | test | `worker-threads-nts.phpt` (passes as a normal user; as root it fails for path reasons) |
| 4 | The 21 `worker-threads-*.phpt` tests pass under ThreadSanitizer with the suppression file and the two Zend patches | verified | 39 worker tests (threads, io, parallel-sync, async-fatal-error): zero TSAN reports; 4 failures that are not product defects (parallel-sync and two PostgreSQL timing tests under TSAN; one leftover port bind). Run on 43d299b208 with the patches applied as files; **not re-run on c4758cff73** |
| 5 | Every TSAN race report is in code this series does not own, except one fixed here | verified | triage of 20 report files (124 worker tests): opcache statistics counters and interned strings, `zend_jit_deactivate`, `zend_fiber_get_page_size` (upstream, made reachable by threads; fixed by `5228502b7c`), ext-parallel `Sync` recursive mutex (documented limit), and `php_stdio_nowait_unsupported` (this series; fixed by `b79f2ed6bd` in piece 1). None involves `php_scheduler.c`, the fiber slot structures or the FPM thread state |
| 6 | `worker.threads` beats processes for CPU-bound requests | pending | no CPU-bound benchmark exists; on the IO-bound benchmark page threads do not beat fibers (see Performance) |
| 7 | Behaviour under load with `worker.threads` above 1 beyond the tests | pending | not measured; TSAN not run under real load; JIT with threads not run |
| 8 | musl, macOS, BSD | pending | not built (musl handled by the 8 MiB stack rule, untested) |
| 9 | php-src CI matrix | pending | CI has never run on the fork |
| 10 | Lock-free page size compiles with MSVC | pending | the pushed patch uses `__atomic_*`; an unpushed commit uses C11 atomics; the two have to be reconciled |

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
the workload. On the IO-bound benchmark page threads did not beat fibers (see Performance);
a CPU-bound workload is not measured (**PENDING**).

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
  boots the application again. JIT: the worker tests ran under JIT on an NTS build only; ZTS
  with JIT and TSAN with JIT were not run **PENDING**. The TSAN reports of opcache and JIT
  statistics are in upstream code and are suppressed in the notes' suppression file.
- **Platforms:** Linux aarch64 ZTS built and tested. Needs `max_execution_timers` so that
  `max_execution_time` is per thread; a build without it refuses the setting. macOS, BSD:
  not built.
- **Performance:** one IO-bound page (`pg_sleep` 20 ms, `wrk -t4 -c128`, ZTS release,
  three rounds per row, `BENCHMARKS.md`): 16 workers reach 752 requests/s as processes and
  754 as threads, with 302 and 213 MB; 4 x 1 x 32 (four children, fibers only) 6,110 and
  4 x 4 x 8 6,120, 1 x 16 x 8 6,112, all at the limit of the shared machine, the first with
  109 MB and the others 196 to 223 MB. Threads therefore saved memory against processes and
  added nothing over fibers on this page. 1 x 64 x 8 (512 in flight, 128 connections) was 5 %
  slower with a higher p99, cause not investigated. **Not measured:** a CPU-bound page,
  overload, thread counts beyond one machine of 14 cores, the cost of the shared-socket
  wake-up, and `worker.threads` with the unused path (NTS builds refuse it; the ZTS
  unused path against the base is not measured).
- **Security:** everything in piece 4 applies to the whole child, now across threads.
  Threads isolate PHP's own state; they do not isolate memory. A crash ends every thread; a
  bug in a non-thread-safe extension can corrupt another thread's data. A request that uses
  CPU for long stalls only its own thread's fibers; threads share the helper-thread pool
  (`worker.max_helper_threads`), so lookups queue behind other threads'. Not acceptable for
  mutually untrusted code in one pool.
- **Maintenance:** about 2,590 added lines against piece 4, 22 of 43 files tests.

## Tests, sanitizers

21 `worker-threads-*.phpt` files [test]. ThreadSanitizer (ZTS, ext-parallel built with
TSAN), 2026-12-13, on 43d299b208 with the patches below applied:

- **Longjmp aborts.** Eight tests (`worker-async-fatal-error`, `-terminate-once`, `-timeouts`,
  `worker-io-pg-timeouts`, `-copy`, `-abort`, `worker-parallel-terminate`, `-execution-time`)
  aborted with "can't find longjmp buf". Cause: ThreadSanitizer keeps one list of `setjmp`
  buffers per thread and Zend does not tell it about fiber stack switches, so with two or
  more suspended request fibers the first bailout discards the others' buffers. A pure C
  reproduction with two `ucontext` contexts aborts the same way and passes once
  `__tsan_create_fiber` and `__tsan_switch_to_fiber` are used. The commit `fe7ddc82ae`
  (27 lines, `Zend/zend_fibers.c`, under `__SANITIZE_THREAD__` only) does that; with it the
  worker tests of that build passed (63 pass, 0 fail, 14 skip) with no longjmp report. It
  affects no non-TSAN build.
- **Shutdown failures of 15 `worker-parallel-*` tests.** Not a product defect: the FPM
  master's SIGTERM reaches a child whose disposition is the default, which Zend signals
  perform by `sigaction(SIG_DFL)` and `raise()`; under TSAN the `raise()` does not end the
  process, so the child lives until the master's SIGKILL after `process_control_timeout`
  (10 s in `worker-parallel.inc`) while the tester waits 3 s. With the timeout at 1 s, 13 of
  the 15 pass; the setting was not committed.
- **Data races.** Triage in "Verified against", claim 5. Suppressions:
  `notes/tools/worker-threads-tsan.supp` (opcache statistics and interned strings, the JIT
  profile counter, the ext-parallel `Sync` mutex; the entry for `zend_fiber_get_page_size`
  is no longer needed after `5228502b7c`).
- **Result.** 124 worker tests: 102 pass, 15 fail (13 shutdown timing above, 2 PostgreSQL
  timing under TSAN), 0 longjmp reports. With the suppression file and both patches, 39
  selected worker tests: zero TSAN reports.
- **Not covered:** TSAN on `c4758cff73` itself, with JIT, with `worker.threads` above 1
  under real load, and reports outside `sapi/fpm/tests/worker-*`.

## Relationship to Io\Poll and the Scheduler ABI RFC

Not directly relevant: this piece changes how many PHP threads a child runs, not how a
request waits. The hook is installed once for the process before the threads start
(`01-io-wait-hook.md`, claim of ownership), and each thread has its own scheduler
(`03-worker-scheduler.md`). The Scheduler ABI RFC [verified: draft v0.9, PR 22561 open,
read 2026-12-12] does not mention a per-thread SAPI model that was found; whether a scheduler
on it would run per thread is not known.

## Open Questions during discussion (to be empty at the vote)

1. `setlocale()` / `putenv()` with threads: documented, not fixed.
2. Scoreboard and process-manager decisions at 1/N load (every child counts as busy).
3. `request_slowlog_timeout` unsupported.
4. Wake-up cost of all threads on one socket: unmeasured.
5. musl and macOS: untested.
6. A benchmark that shows when threads beat processes (the IO-bound page does not).
7. Which atomic form to use for the lazy page size so that it compiles everywhere.

## Future Scope

Per-thread locale if a small safe implementation appears; exclusive wake-up on Linux.

## Voting Choices

Primary: "Add `worker.threads` to FPM worker mode in PHP 8.7 as specified?" Yes/No/Abstain, 2/3
majority; its own vote, after piece 4's.

## Patches and Tests

Branch `topic/fpm-threads` <PR URL>. Tests above. CI matrix **PENDING** (CI has never run on
the fork).

## References

Working notes: `notes/rfc-material/{README,THREAT-MODEL,ISOLATION}.md`,
`notes/tools/check-zts-statics.php`, `notes/tools/worker-threads-tsan.supp`.

## Rejected Features

None yet. Considered and not included: per-thread locale; refusing `setlocale()` with threads
(see "Design decisions" above); one listening socket per thread.

## Changelog

* 2026-12-13 0.1: Initial draft (not published). ThreadSanitizer results and the two Zend
  commits added; line counts re-measured.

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
