# Piece 3: SAPI-neutral fiber scheduler (`main/php_scheduler.{c,h}`)

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/worker-scheduler`
(`main/php_scheduler.c` 619 lines, `main/php_scheduler.h` 199 lines; merges
`topic/io-hook` and `topic/request-state`).

Tags: **[verified: where]** read at the named source (re-check before posting); **[code]**
true of the branch tip; **[test: name]** backed by a test in the branch; **PENDING** not
final. Claims about other projects that are not **[verified]** are not in the body.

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
- **Opcache/JIT:** none known; not tested **PENDING**.
- **Platforms:** Linux aarch64, NTS and ZTS built and tested. Uses `zend_hrtime()`, `poll()`
  through `php_poll2()`, fibers and `ZEND_TLS`; no atomics or pthread calls. macOS and BSD:
  not built. Windows: compiles to nothing.
- **Performance:** unused path **PENDING** (a SAPI that does not call it pays nothing at
  runtime; the file is compiled in). Used path: see `04-fpm-worker-mode.md` (**PENDING**).
- **Security:** one process serves the requests of a thread; see `04` threat model.
- **Maintenance:** 818 lines. It is the one place where "what happens at a wait" lives
  once the hook is installed.

## Open Issues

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

Only if posted as its own RFC: primary Yes/No/Abstain, 2/3. If folded into `04`, it is one
vote with that RFC.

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
