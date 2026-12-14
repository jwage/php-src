# Piece 3: SAPI-neutral fiber scheduler (`main/php_scheduler.{c,h}`)

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/worker-scheduler`
(`main/php_scheduler.c` 619 lines, `main/php_scheduler.h` 199 lines; merges
`topic/io-hook` and `topic/request-state`).

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
that passed in the run named; **pending** = not done or not known. In the body the same
tags appear inline as [verified: where], [code], [test: name], PENDING. Claims about
another project that are not verified are not in the body; they are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-13. Base `a994c624f0` (php-src master when the work began; later master commits are not merged in).
Branch `topic/worker-scheduler` tip 60158c572a (pushed; it merges `review/sched-base`, which
holds `topic/io-hook` and `topic/request-state`; 6 files, +855/-1 against that base).
Consumer and tests: `topic/fpm-worker` dbeb2fd7fb; integration `fpm-async` c4758cff73.
Not in the pushed tips (local commits, not pushed): `bd23809ffe` (zend_test builds on
Windows without the POSIX-only hook), `62162031a3` (C11 atomics instead of GCC builtins for the
lazy fiber page size, which the pushed patch writes with `__atomic_*`), `5815703a30` (macOS
environment access in `proc_open`). Statements about Windows and macOS rest on reading, not
on a build.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | `main/php_scheduler.c` is 619 lines and `php_scheduler.h` 199 | code | `wc -l` at 60158c572a |
| 2 | The branch builds alone (debug NTS) and its suites pass with no failure beyond the known ones | verified | `Zend/tests`, `ext/zend_test`, `general_functions`: 6,218 run, 6,215 pass, 2 known failures; `sapi/fpm/tests` 149 of 149 pass; run 2026-12-13 |
| 3 | The branch has no consumer and no test of its own | code | nothing in it calls `php_scheduler_init()` |
| 4 | Behaviour of the scheduler (isolation, timeouts, hook ownership, unwinding, userland fiber) | test | the `worker-async-*.phpt` files of the FPM series; on the integration tip all pass except the reproduction of a known defect in the process-manager accounting (see `04`) |
| 5 | A bailout (fatal error, timeout) in one of several suspended request fibers works | test | `worker-async-fatal-error.phpt`, `worker-async-timeouts.phpt`: under ThreadSanitizer they aborted with "can't find longjmp buf" until TSAN was told about fiber stack switches (annotation patch, `fe7ddc82ae`, in `topic/fpm-threads`); the cause was TSAN's bookkeeping and the same code passes under ASAN and in non-sanitizer builds |
| 6 | No data race in the scheduler or its slot structures under ThreadSanitizer | verified (partial) | TSAN triage of 124 worker tests: no report involves `php_scheduler.c`; every report is in opcache, JIT, the fiber page size or the ext-parallel mutex. Run on 43d299b208 plus patches, not on c4758cff73 |
| 7 | `max_execution_time` is counted per slice | code | `php_scheduler.c`; behaviour test in the FPM series |
| 8 | Works under JIT | verified (partial) | worker tests with `opcache.jit` tracing and function: no new failure on NTS debug at c4758cff73; ZTS JIT not run |
| 9 | Cost of the unused path | pending | the file compiles in; whole series is within noise (`BENCHMARKS.md`), this piece alone is not measured |
| 10 | Whether it can run on the Scheduler ABI, or beside it | pending | not tried |
| 11 | macOS, BSD builds; Windows (compiles to nothing) | pending | not built |
| 12 | A second consumer | pending | none written |

## Kind of proposal, and the main problem

This piece has **no consumer and no test of its own in its branch**: nothing in
`topic/worker-scheduler` calls `php_scheduler_init()`. Its consumer is FPM worker mode
(`04-fpm-worker-mode.md`), and its tests are `sapi/fpm/tests/worker-async-*.phpt`. Posted
alone it would be dead code, which reviewers reject. Two ways to submit, to be decided
with the user:

- **Recommended:** do not post it alone. Include it as a section of the FPM worker RFC
  (`04`) and as a commit series in that PR, labelled "SAPI-neutral so that other SAPIs can
  use it". It then has a consumer and tests.
- Alternative: a PR after `02`, accompanied by a `zend_test` consumer (a SAPI-like probe
  that drives `php_scheduler_*` without FastCGI). Not written yet. **Gap.**

Below is the text for either: a description of the module and its contract, structured
like an RFC so it can be pasted into `04`.

## What it is

The scheduler is a run queue on top of the request context API (piece 2) and the IO wait
hook (piece 1). The requests of one PHP thread each run on a fiber; when the running
request waits through the hook, its context is set aside and the next request that can
run is continued. Nothing preempts: a request that does not wait holds the others up.
It does not know FastCGI, a process manager or a scoreboard.

```c
php_scheduler_init(&ops, concurrency, process_wide_handler);  /* once per thread */
while (php_scheduler_handle_request(&fcc)) { /* true: a request completed */ }
php_scheduler_abort();                                        /* the script ends */
```

A SAPI supplies `php_scheduler_ops` (21 callbacks, each documented in the header; optional
ones may be NULL): how requests arrive (`poll_new`, `accept`, `tick`), how a request starts
and ends (`bind`, `started`, `read_request`, `finish`), what to do around a switch
(`suspend`, `resume`), draining, `request_terminate_timeout` (`terminate_timeout`,
`expired`), and the warnings (`blocking_limit_ms`, `blocking_warning`,
`wait_not_yielding`).

## Contract points a reviewer will ask about

- **Fibers, from C.** Each request runs on a fiber context created by the scheduler and
  switched with the engine's fiber switch; it adds no PHP fiber API. `EG(active_fiber)` is
  NULL inside a request [code: `php_scheduler_execute()`]. A userland `Fiber` created by a
  request is set aside with the request as one unit; see `worker-async-userland-fiber.phpt`
  [test, in the FPM series].
- **The hook.** The handler is `php_scheduler_io_wait()`. It takes the hook with
  `php_io_wait_claim()` under the owner name `php_scheduler`; if another owner holds it,
  `php_scheduler_handle_request()` throws an `Error` and no requests are overlapped
  [test: `worker-async-hook-owner.phpt`, FPM series]. Outside a request, in a thread that
  has no scheduler, or while fiber switching is blocked (tick functions, signal handlers,
  fiber shutdown) it acts as `poll()` and `wait_not_yielding` is told once per request.
- **Threads.** All scheduler state is `ZEND_TLS`. With several PHP threads each creates its
  own scheduler. The handler is one process-wide pointer, installed once before the threads
  start (`process_wide_handler`).
- **Time limits.** `max_execution_time` is counted per slice of running, not while a
  request waits [code]. `request_terminate_timeout` ends a request that is waiting; one
  that never gives way is not interrupted [test: `worker-async-timeouts.phpt`, FPM series].
- **Unwinding.** When the script ends, requests still in flight are unwound and finished
  with a 500 if headers were not sent (`php_scheduler_abort()`).
- **What blocks.** CPU-bound code and libraries that block in their own code hold every
  request of the thread. `blocking_limit_ms` / `blocking_warning` log a request that runs
  longer than a limit while others wait [test: `worker-async-blocking-warning.phpt`, FPM
  series].

## Backward Incompatible Changes

None for userland. C API: new symbols only; the file compiles to nothing on Windows, where
the hook does not exist.

## Unaffected PHP Versions

Released versions are unaffected. Next minor only (8.7 at the time of writing).

## RFC Impact (short)

- **Extensions:** none directly; they are affected through pieces 1 and 2.
- **SAPIs:** inert until a SAPI calls it. FPM is the first user. A second in-tree user does
  not exist; a port of an out-of-tree SAPI exists as a prototype that is not reviewable
  here [unverified for anyone else; do not cite in the post].
- **Opcache/JIT:** none known. The FPM worker tests passed with `opcache.jit` set to
  tracing and to function on an NTS debug build of the integration tip (no new failure);
  ZTS with JIT was not run **PENDING**.
- **Platforms:** Linux aarch64, NTS and ZTS built and tested. Uses `zend_hrtime()`, `poll()`
  through `php_poll2()`, fibers and `ZEND_TLS`; no atomics or pthread calls. macOS and BSD:
  not built. Windows: compiles to nothing.
- **Performance:** a SAPI that does not call it pays nothing at runtime; the file is
  compiled in. The integrated series is within noise on the unused path (`BENCHMARKS.md`:
  `Zend/bench.php` -0.6 % (-2.1 to +0.9) and +0.5 % (-0.9 to +1.9), Symfony page in classic
  FPM -1.0 % on the median, binary +0.08 % to +0.29 %); this piece alone and ZTS are not
  measured. Used path: `04-fpm-worker-mode.md` and `BENCHMARKS.md` (async rows); the cost of
  one switch is not isolated.
- **Security:** one process serves the requests of a thread; see `04` threat model.
- **Maintenance:** 818 lines. It is the one place where "what happens at a wait" lives
  once the hook is installed.

## Relationship to Io\Poll and the Scheduler ABI RFC

- **Io\Poll.** The scheduler waits with `php_poll2()`, a thin wrapper over `poll(2)` from
  `main/php_network.h`, not with `php_poll_*` (`main/php_scheduler.c`, `php_scheduler_io_wait()`
  and the main loop) [code]. It does not use the Polling API's backends. Moving its wait
  to the poll context API is part of open question 1 of `01-io-wait-hook.md`.
- **Scheduler ABI RFC and php-src PR 22561** [verified: draft v0.9, PR open, 2026-12-12].
  The ABI lets one extension register a scheduler through engine notification points. This
  scheduler is a C module for SAPIs: it creates its own fiber contexts and does not register
  with the ABI. Overlap: both decide who runs next. Difference: this one also owns the
  FastCGI-side steps listed above. Open: could this module be a scheduler registered through
  the ABI, and could both be loaded (the hook has one owner, `php_scheduler` today). A comparison of
  the two is the first thing to do after the private contact.

## Open Questions during discussion (to be empty at the vote)

1. No second consumer in tree (see above).
2. Could this scheduler be written on top of the Scheduler ABI, and could both be active in
   one process? Not known; no test tries [verified that the ABI RFC and PR 22561 exist and
   were open on 2026-12-12; their relation to this module is unknown].
3. Userland event loops (Revolt, Amp) inside a request: experiments exist
   (`notes/ECOSYSTEM-COMPATIBILITY.md`): a wait inside such a loop sets the request aside,
   only one request per thread can be inside a loop at a time, and callbacks of one request
   can run in the next. This is a limit, not a fix. Do not state broader compatibility.
4. PHP signal handlers while a request is parked: untested.
5. A userland `Fiber` waiting inside a request: covered by one test; fibers of one request
   do not wait side by side.

## Future Scope

Per-thread schedulers sharing one run queue; a scheduler built on the Scheduler ABI.

## Voting

Posted as its own piece (decided 2026-12-13): primary Yes/No/Abstain, 2/3. If a later decision
folds it into `04`, it becomes one vote with that RFC.

## Rejected Features

None yet. Not included: a PHP-visible fiber or coroutine API; preemption; a scheduler that
shares one run queue across threads.

## Changelog

* 2026-12-13 0.1: Initial draft (not published). Counts and results re-verified against
  tip 60158c572a.

---

## Prior discussion and how this differs

- **Scheduler ABI RFC and PR 22561** [verified: RFC draft v0.9 and the PR, open, 2026-12-12].
  It lets one extension register a scheduler through engine notification points and adds no
  PHP symbols; IO remains blocking in it. This scheduler is a plain C module that does not
  register with, or require, that ABI. It also handles things that proposal does not claim:
  reading the request inside the fiber, `max_execution_time` per slice, the response flush,
  unwinding at script end. Which of the two should own the "switch on IO wait" step if the
  ABI lands is open.
- **True Async RFC** [verified: canceled; 1.6 vote started and was stopped, 1.7 vote never
  held]. It proposed userland coroutines, scopes and cancellation; this proposes none. The
  review of those threads ranked size of the proposal, shared global state and an exact list
  of suspension points as the main concerns [verified: the working notes' reading of five
  threads]. The exact list here is the hook's call sites (`notes/rfc-material/SUSPENSION-POINTS.md`).
- **Fibers.** The scheduler uses engine fibers from C and adds no fiber API [code].
- **Ruby's Fiber Scheduler** is the closest precedent: a per-thread scheduler consulted when
  a non-blocking fiber would block, hooks added over several releases, opt-in
  [verified: Ruby 3.0 release news and docs, as read for `notes/LANGUAGE-PRECEDENTS.md`].

## Unverified, do not use

- Any statement that the scheduler interoperates with Swoole, RoadRunner or AMPHP
  [unverified].
- That a FrankenPHP port uses this API [unverified].
