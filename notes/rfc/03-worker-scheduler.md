# Piece 3: SAPI-neutral fiber scheduler, an IO provider (`main/php_scheduler.{c,h}`)

DRAFT. Not posted, not sent. Rewritten 2026-12-14 for the scheduler as an IO provider on the
API of php/php-src pull request 23997 (the earlier version described a `poll()`-shaped hook
handler claimed by name; that design is kept on the `archive/own-hook-*` branches). Written
from `topic/worker-scheduler` (2bb2946324): `main/php_scheduler.c` 1,021 lines,
`main/php_scheduler.h` 209 lines, 28 files changed, +2,514/-1 against `topic/request-state`.

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
(that it passed is a separate statement); **pending** = not done or not known. See
`REVIEW-GUIDE.md`. Claims about another project that are not verified are collected under
"Unverified, do not use".

## Verified against

Date: 2026-12-14. Base `a994c624f0`. `topic/worker-scheduler` 2bb2946324 (based on
`topic/request-state`, which is based on `topic/io-all`). Consumer and its tests:
`topic/fpm-worker` 9a8e56376e; integration `fpm-async` c54a83ca3c.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | The scheduler registers as an IO provider per thread through `php_io_hooks_ext_register()`, owner `"php_scheduler"`, with a `can_yield` callback; capability flags are 0 | code | `php_scheduler_own_provider()`, `php_scheduler_ext_ops` in `main/php_scheduler.c` |
| 2 | `php_scheduler_handle_request()` installs the provider and throws an `Error` ("Requests cannot run side by side: the IO provider is owned by ...") when another provider is installed on the thread; the provider is removed when the loop ends or by `php_scheduler_abort()` | code | `php_scheduler_handle_request()`, `php_scheduler_uninstall_provider()` |
| 3 | The branch has a consumer and tests of its own: a `zend_test` function plays a SAPI (`zend_test_scheduler_probe()`), with 16 `ext/zend_test/tests/scheduler_*.phpt` files | code, test | `ext/zend_test/test.c`, `test.stub.php`; names in "Tests" |
| 4 | FPM async worker mode is the in-tree consumer | code | `sapi/fpm/fpm/fpm_worker.c` on `topic/fpm-worker`; tests `sapi/fpm/tests/worker-async-*.phpt` |
| 5 | Suite results for the stack | verified (earlier run) | `REVIEW-DEFERRED.md`; not re-run for this document |
| 6 | TSAN: no report involves `php_scheduler.c` in the triage of 124 worker tests; the reports are in opcache, JIT, the fiber page size and the ext-parallel mutex | verified (partial) | triage of the earlier layout, before the rebuild; `REVIEW-DEFERRED.md` ("TSAN coverage is partial") |
| 7 | Cost of the unused path | pending | the file compiles in; not measured on the rebuilt stack |
| 8 | Whether it can run on the Scheduler ABI, or beside it | pending | not tried |
| 9 | macOS builds (scheduler tests pass); BSD, Windows (compiles to nothing) | verified (macOS), pending (BSD) | `REVIEW-DEFERRED.md` |
| 10 | A second in-tree consumer | pending | none written |

## What it is

The scheduler is a run queue on top of the request context API (piece 2) and an IO provider
(piece 1). The requests of one PHP thread each run on a fiber created by the scheduler; when the
running request waits through the provider, its request context is set aside and the next
request that can run is continued. Nothing preempts: a request that does not wait holds the
others up. It does not know FastCGI, a process manager or a scoreboard.

```c
php_scheduler_init(&ops, concurrency);            /* once per thread, idempotent */
while (php_scheduler_handle_request(&fcc)) { }    /* true: a request completed */
php_scheduler_abort();                            /* the script ends */
```

A SAPI supplies `php_scheduler_ops` (callbacks documented in the header; optional ones may be
NULL): how requests arrive (`poll_new`, `accept`, `tick`), how a request starts and ends
(`bind`, `started`, `read_request`, `response_end`, `finish`), what to do around a switch
(`suspend`, `resume`), draining, `request_terminate_timeout` (`terminate_timeout`, `expired`),
and the warnings (`blocking_limit_ms`, `blocking_warning`, `wait_not_yielding`).

## The provider

What `php_scheduler_io_run()` does with each operation [code]:

| Operation | Answer |
|---|---|
| Poll, Timer, Any of Poll and Timer members | parks the running request on the members' descriptors and the first deadline; continues it when a descriptor is ready or the deadline has passed; a wakeup with nothing ready waits again |
| WaitPid, SigWait | parks on the operation's descriptor (the process or signal source) |
| Read, Recv, Accept, Write, Send, Connect | reaches the provider only after the syscall found it would block (flags 0: no `DIRECT_DATA`); the request is parked on the descriptor and the answer is `READY`, so the core tries the call again. A Connect the core has not started is left to the core |
| GetAddrInfo, GetNameInfo | run on a helper thread through `php_offload_run()` while the request is parked |
| Fsync, regular files, anything else | `UNSUPPORTED`: the core does it, blocking, as without a provider |
| any wait made outside a request slot, or while `zend_fiber_switch_blocked()` (tick functions, signal handlers, fiber shutdown) | `UNSUPPORTED`; `wait_not_yielding` is told once per request |

`php_io_can_yield()` is true on a thread that has a scheduler. A thread without one has no
provider (the provider is per thread): its waits are the core's, and nothing is offloaded or
switched to non-blocking IO on its behalf [code].

**Cancellation.** A request that is torn down while it waits (`request_terminate_timeout`, an
abort, the script ending) has its wait fail with `ECANCELED` and the unwind exception of
`exit()` pending (`zend_throw_unwind_exit()`): destructors and shutdown functions run, `catch`
and `finally` blocks do not take it. Every later wait of that request fails the same way, also
after code swallowed the exception. What the request writes from then on is dropped
(`php_output_set_abandoned()`), and the response is a 500 if no header was sent [code:
`php_scheduler_wait_cancelled()`; test: `scheduler_abort_not_catchable.phpt`,
`scheduler_abort_swallowed.phpt`, `scheduler_abort_provider_ops.phpt`].

**Time limits.** `max_execution_time` is counted per slice of running, not while a request
waits [code: `zend_set_timeout()` in `main/php_scheduler.c`; test: `scheduler_abort_max_execution_time.phpt`].
`request_terminate_timeout` ends a request that is waiting; one that never gives way is not
interrupted. `blocking_limit_ms` / `blocking_warning` report a request that runs longer than a
limit while others wait [test: `scheduler_warning_while_reading.phpt`, `worker-async-blocking-warning.phpt`].

## Contract points a reviewer will ask about

- **Fibers, from C.** Each request runs on a fiber context created by the scheduler and
  switched with the engine's fiber switch; no PHP fiber API is added. `EG(active_fiber)` is NULL
  inside a request. A userland `Fiber` created by a request is set aside with the request as one
  unit [test: `worker-async-userland-fiber.phpt`].
- **Ownership.** One provider per thread. A scheduler cannot run next to another provider on
  the same thread; the `Error` above names the holder [test: `worker-async-hook-owner.phpt`].
- **Threads.** All scheduler state is `ZEND_TLS`. With several PHP threads each creates its own
  scheduler and installs its own provider while its loop runs; the schedulers never meet.
- **Unwinding.** When the script ends, requests still in flight are unwound and finished
  (`php_scheduler_abort()`) [test: `scheduler_abort_in_fiber.phpt`, `scheduler_finish_bailout.phpt`].
- **What blocks.** CPU-bound code, libraries that block in their own code, and the operations
  the provider answers `UNSUPPORTED` hold every request of the thread
  (`rfc-material/BLOCKING-IO.md`).

## Tests [test]

In the branch (no SAPI needed): `ext/zend_test/tests/scheduler_{basic,abort_in_fiber,
abort_max_execution_time,abort_not_catchable,abort_offload,abort_provider_ops,abort_swallowed,
complete_failure,expired_in_output_handler,expired_waits_again,finish_bailout,finish_wait_fails,
provider_socket_ops,provider_unsupported_ops,provider_waits,warning_while_reading}.phpt`, using
`zend_test_scheduler_probe()`, `zend_test_scheduler_wait()` and `zend_test_scheduler_request()`.
With a SAPI (`topic/fpm-worker`): `sapi/fpm/tests/worker-async-*.phpt` (isolation, overlap,
timeouts, fatal errors, client abort, userland fibers, hook owner and others).

## Backward Incompatible Changes

None for userland. C API: new symbols only; the file compiles to nothing on Windows, where there
is no scheduler.

## Unaffected PHP Versions

Released versions are unaffected. Next minor only (8.7 at the time of writing).

## RFC Impact (short)

- **Extensions:** none directly; they are affected through pieces 1 and 2.
- **SAPIs:** inert until a SAPI calls it. FPM is the first user; there is no second in-tree
  user. A port to an out-of-tree SAPI exists as a prototype that is not reviewable here
  [unverified for anyone else; do not cite].
- **Platforms:** Linux NTS and ZTS and macOS (scheduler tests); BSD not built; Windows compiles to
  nothing. It uses `zend_hrtime()`, `poll()` through `php_poll2()`, fibers and `ZEND_TLS`.
- **Performance:** a SAPI that does not call it pays nothing at runtime. Used-path numbers are
  in `BENCHMARKS.md` (earlier layout, not re-measured).
- **Maintenance:** about 1,230 lines in two files. It is the one place where "what happens at a
  wait" lives once a provider is installed.

## Relationship to Io\Poll and the Scheduler ABI RFC

- **Io\Poll.** The scheduler parks a request with `poll(2)` through `php_poll2()` in its own
  loop, not with the `php_poll_*` backends. `Io\Poll\Context::wait()` under the scheduler: the
  code on `topic/fpm-worker` waits through the provider when the thread can yield (commit
  af7184f3f0, test `ext/standard/tests/poll/poll_wait_scheduler.phpt`); `REVIEW-DEFERRED.md` (D5)
  and `UPGRADING.INTERNALS` say it does not. Reconcile before posting.
- **Scheduler ABI RFC and php-src PR 22561** [verified: draft v0.9, PR open, 2026-12-12]. The ABI
  lets one extension register a scheduler through engine notification points. This scheduler is
  a C module for SAPIs: it creates its own fiber contexts and does not register with the ABI.
  Both decide who runs next; this one also owns the FastCGI-side steps listed above. Open:
  could it be a scheduler registered through the ABI, and could both be loaded (a thread has one
  IO provider). A comparison of the two is not done.

## Open Questions during discussion (to be empty at the vote)

1. No second consumer in tree.
2. Could this scheduler be written on top of the Scheduler ABI, and could both be active in
   one process? Not known; no test tries.
3. Userland event loops (Revolt, Amp) inside a request: experiments exist
   (`ECOSYSTEM-COMPATIBILITY.md`, measured on the earlier layout): a wait inside such a loop sets
   the request aside, only one request per thread can be inside a loop at a time, and callbacks of
   one request can run in the next. A limit, not a fix.
4. PHP signal handlers while a request is parked: untested.
5. A userland `Fiber` waiting inside a request: covered by one test; fibers of one request do not
   wait side by side.
6. `php_scheduler.h` still says in its header comment that reads, writes, accept, connect and
   name resolution are answered `UNSUPPORTED`; the code parks the data operations and runs name
   lookups on a helper thread (see the table). The comment is stale and is to be fixed on the
   branch.

## Future Scope

Per-thread schedulers sharing one run queue; a scheduler built on the Scheduler ABI.

## Voting

Posted as its own piece (decided 2026-12-13): primary Yes/No/Abstain, 2/3. If a later decision
folds it into piece 4, it becomes one vote with that RFC.

## Rejected Features

None yet. Not included: a PHP-visible fiber or coroutine API; preemption; a scheduler that
shares one run queue across threads.

## Changelog

* 2026-12-14 0.2: Rewritten for the scheduler as a provider on the API of 23997 (not published).
* 2026-12-13 0.1: Draft for the earlier design (not published; superseded).

---

## Prior discussion and how this differs

- **Scheduler ABI RFC and PR 22561** [verified: RFC draft v0.9 and the PR, open, 2026-12-12].
  Engine notification points so an extension can register a scheduler; no PHP symbols; IO remains
  blocking in it. This scheduler is a plain C module that does not register with, or require,
  that ABI. It also handles reading the request inside the fiber, `max_execution_time` per slice,
  the response flush and unwinding at script end.
- **True Async RFC** [verified: canceled; 1.6 vote started and was stopped, 1.7 vote never held].
  It proposed userland coroutines, scopes and cancellation; this proposes none. The reading of
  those threads ranked the size of the proposal, shared global state and an exact list of
  suspension points as the main concerns [the working notes' reading of five threads]. The exact
  list here is `rfc-material/SUSPENSION-POINTS.md`.
- **Fibers.** The scheduler uses engine fibers from C and adds no fiber API [code].
- **Ruby's Fiber Scheduler** is the closest precedent: a per-thread scheduler consulted when a
  non-blocking fiber would block, hooks added over several releases, opt-in [verified: Ruby 3.0
  release news and docs, as read for `LANGUAGE-PRECEDENTS.md`].

## Unverified, do not use

- Any statement that the scheduler interoperates with Swoole, RoadRunner or AMPHP [unverified].
- That a FrankenPHP port uses this API [unverified].
