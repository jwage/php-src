# Compatibility with the userland async ecosystem

> **Status 2026-12-14.** The measurements here were made on the earlier layout of this work (own IO hook, branch `fpm-async` before the rebuild on the API of pull request 23997). They have not been re-measured on the rebuilt stack. See `BRANCHES.md`.

What happens when the userland async libraries (Revolt, Amp, ReactPHP) and the
worker scheduler (`worker.concurrency` above 1, with the IO wait hook of the earlier layout, now the IO provider) run in the
same process. This page is a record of experiments, not a recommendation. It does
not compare the projects' merits.

How to read the claims:

- **[run]** observed on the build and date given below; the command is next to the
  result. Numbers come from a noisy shared machine: only relative values are
  meaningful, and a result seen once is marked "once".
- **[code]** read from the source named; not run.
- **[unverified]** not run and not read to the end. Listed again at the end.

The rule that follows from the results is in `IO-HOOK.md`, "Who owns a wait".

## Setup

| | |
|---|---|
| Date | 2026-12-12 and 2026-12-13 |
| Build | `fpm-async` stack with the topic branches merged, NTS debug build, Linux arm64 in a container (`/build/integ-nts`); the ownership tests were built in `/build/exp-nts` |
| Libraries | `revolt/event-loop` and `amphp/amp` v3 with `amphp/http-client`, installed with Composer into `eco/vendor`; ReactPHP from an earlier experiment (`reactphp-experiment/`) |
| Revolt drivers | `IoPollDriver` (the default on this build, it uses `Io\Poll`) and `StreamSelectDriver` |
| Services | slow HTTP endpoint (500 ms), PostgreSQL (`pg_sleep`), nginx in front of FPM pools started by a small script (`fpm.sh`: static pool, one child, `worker.script`, `worker.concurrency` as given) |
| Load | `curl` in parallel for the correctness runs, `wrk -t2 -c64 -d8s` for the throughput run |

Every FPM request in these runs is served by one child with `worker.concurrency`
requests in flight; "overlapped" means N requests that each wait 500 ms finished
in about 500 ms and not in N times that.

## 1. Revolt / Amp loop inside a request fiber, `worker.concurrency = 8`

Worker script: `require vendor/autoload.php`, then
`php_worker_handle_request()` with a handler that, by `?m=`, waits with
`Amp\delay()`, `Amp\Http\Client`, `usleep()`, `file_get_contents()` to the slow
endpoint, PDO pgsql, a userland `Fiber` or a mix.

| Request body waits in | 8 at once, wall time (500 ms each) | Result |
|---|---|---|
| `usleep()` | 514 ms | overlap [run] |
| `file_get_contents()` of a slow local server | 532 ms | overlap [run] |
| PDO pgsql `pg_sleep` | 545 ms | overlap [run] |
| `usleep()` inside a userland `Fiber` | 537 ms | overlap [run] |
| `file_get_contents()` inside a userland `Fiber` | 522 ms | overlap [run] |
| `Amp\delay()` | 1026 ms | 1 request in 8 served; the other 7 end with `Error: Must call resume() or throw() before calling suspend() again` (DriverSuspension.php:85) [run] |
| `Amp\Http\Client` request | 1678 ms | same error for 7 of 8 [run] |

Commands: `par.sh 8 "http://127.0.0.1:50080/p50101/x?m=<mode>" 3` against a pool
with `w1.php` and `worker.concurrency = 8`; the same with
`env[REVOLT_DRIVER] = Revolt\EventLoop\Driver\StreamSelectDriver` (pool 50102),
with the same results. Each of the modes works alone, in sequence, and in two
requests where only one of them uses the loop (below).

Findings:

- No deadlock and no double scheduling was seen. A wait inside the loop reaches
  the hook (the `Io\Poll` epoll wait and `stream_select()` both call
  `php_io_wait_handler` (the earlier layout; now a provider operation), `main/poll/poll_backend_epoll.c`, `ext/standard/streamsfuncs.c`)
  and the request is set aside like any other. [run, code]
- **Two requests cannot be inside Revolt at the same time.** Revolt keys a
  suspension on `Fiber::getCurrent()`. A request fiber is not a `Fiber` object
  (`EG(active_fiber)` is null there, see `REQUEST-CONTEXT.md`), so every request
  gets the same suspension, the one Revolt keeps for `{main}`. The second request
  to suspend finds it pending and Revolt throws. [run, code:
  `DriverSuspension::__construct` reads `\Fiber::getCurrent()`]
- A request in the loop does not hold up the others. With A in `Amp\delay(1.0)`
  and B starting 100 ms later: B (`usleep` 0.5 s) ended after 507 ms, A after
  1010 ms; with B on PDO: 521 ms and 1011 ms. `two.sh 50101 "m=delay&s=1.0" "m=usleep"`. [run]
- The driver made no difference to any of this (`IoPollDriver` and
  `StreamSelectDriver`). `EvDriver` and `UvDriver` need ext-ev / ext-uv. A build
  of ext-ev against the tree failed (no `phpize` in the container; the sources
  need headers it does not have) and was abandoned. [unverified: ext-ev, ext-uv]
  Both would reach the hook only through their own `ev_run()` / `uv_run()` wait,
  which do not call it [code, not read in their sources]; they would block the
  child, as any native event loop does.
- A client that goes away while its request waits in `Amp\delay(2.0)` and the next
  requests: same error for the one that overlapped the abandoned loop; later
  requests in the same child ran. [run, once]

Verdict: PASS for unmodified blocking code in a request, PASS for one request
using the loop at a time, FAIL for two requests in the loop at once. The failure is
a Revolt limitation, not a scheduler defect; the loop needs one `Fiber` per
request (a `Fiber` object around the request code) to be told apart. See
"Wrapping the request in a Fiber" below.

### Wrapping the request in a Fiber

With the request code started in a `Fiber`, Revolt sees one suspension per
request. That is what the "ufiber" modes above do for `usleep()` and
`file_get_contents()`. Amp inside such a Fiber with several requests at once was
not run as a separate experiment. [unverified]

## 2. An Amp or ReactPHP client call inside `php_worker_handle_request()`, concurrency 1 and 16

### Loop state across requests

`w2.php` leaves things behind on purpose, one mode each, then serves ordinary
requests. Pool `50104`, `worker.concurrency = 4`.

| Left behind by request A | Seen afterwards [run] |
|---|---|
| `EventLoop::repeat(0.05, ...)` | `[TICK from request A]` printed into the responses of requests B, C, E, F, for as long as those requests wait |
| an unawaited `Amp\async()` that finishes later | `[TASK from request D finished]` printed into the response of a later request |
| a stream with a read watcher | `[READABLE from request G]` printed into later responses; the process had 13 descriptors instead of 11 |

So loop state does not leak in the sense of data, but callbacks the request
registered **do outlive it** and run, writing to whichever request is current.
The worker mode resets the engine and extension state at the end of a request
(`REQUEST-CONTEXT.md`); a userland loop is a global of the script, and nothing
resets it. A worker script that uses a loop has to cancel its watchers at the end
of each request. This is the same as with any long-lived worker that uses a loop
and is not specific to the hook. [run]

### Concurrency 1

With `worker.concurrency = 1` (no scheduler, the hook is not installed) the same
scripts behave as in a CLI loop: every mode in the table above works, one request
at a time. [run: sequential requests for each mode, no errors]

### Concurrency 16

`mix.sh 50105 "m=wait&s=1.0&id=amp" "m=usleep&id=b1" ...` (one Amp request and
15 blocking ones at once, `worker.concurrency = 16`): the 15 blocking requests
ended in 640 to 657 ms (500 ms of waiting, plus the burst), a few at about 320 ms
(requests that ran after others had ended). Unmodified blocking code overlapped:
PASS. The Amp request in that run failed with the D1 defect below, not with a loop
error. [run]

### Defect found on the way: "Class not found" (D1)

In 3 of 25 runs of a burst of 16 requests, the first request to run saw no
autoloaders (`count(spl_autoload_functions()) == 0`) and failed with `Class
"Revolt\EventLoop" not found`. The same happened with a script that only
registers a loader. `w4.php`, 25 starts of a pool and a burst of 16 each.

Cause [code]: the worker records its boot state (the autoloaders the script
registered, among others) the first time it accepts a request, in
`fpm_async_read_request()`; but reading a request is the first place a request
can wait, so a request that gave way before the baseline was recorded left the
thread in a state with nothing recorded, and the next request started from it.
`spl_state_suspend()` installs a copy of `spl_boot_autoloaders` for the next
request; that was empty.

Fix: record the baseline before the first request can give way (in
`fpm_async_bind()` / before `fcgi_read_accepted()`), handoff
`fpm-worker--baseline-before-first-yield.patch`. The test
`worker-async-baseline-burst.phpt` fails without it (the second request sees 0
loaders and `lazy` false) and passes with it. [run]

### The hypothesis that was wrong

The first guess was a race between requests that include or autoload the same cold
file. 12 MB and 150 MB class files, evicted from the page cache, were requested
by two requests 30 to 90 ms apart (`race.sh 50106 Q003 0.03`): both succeeded, the
second without waiting. Includes are not a suspension point (the file is read
directly), so that race cannot occur. [run] The cause was D1 above.

### Garbage collection runs other requests' destructors

`gc_collect_cycles()` in one request ran the destructors of garbage left by other
requests, and a destructor that waits (`usleep()`) waited inside that request:
4 requests that each made 3 cyclic objects with a 150 ms destructor took 1840 ms
instead of about 450 ms; in a mix a request ended after 943 ms having collected
60012 objects. [run, `w6.php` `m=gcdtor`] This is the thread-wide garbage
collector, not the hook; a script that cannot afford it disables the cycle
collector in the request path or collects between requests. Whether a wait in a
destructor run by the collector may suspend is stated in `SUSPENSION-POINTS.md`.

### Userland `Fiber` that waits

`w6.php`: `nested` (a Fiber in a Fiber, the inner one waits): 4 requests in 407 ms.
`fiberloop` (a loop that resumes a Fiber three times, each time waiting): 1217 ms
for 4 requests of 3 × 400 ms: overlapped. `share` (request A parks a Fiber in a
hooked call; request B calls `resume()` on it): B gets `FiberError: Cannot resume
a fiber that is not suspended`, because the Fiber is `running` for the engine
while its request is set aside; A finishes normally. [run]

Client abort while parked in a Fiber (three times, then normal requests): the next
requests were served. `request_terminate_timeout = 1` with a 1.5 s wait inside a
Fiber next to two normal requests: the normal ones took 406 ms each, the long one
was ended at about 1.4 s, a "request timed out" warning was logged, and the child
was replaced. [run, once; no phpt]

## 3. ReactPHP as the scheduler, or the core scheduler with one kernel per slot

The earlier experiment (`reactphp-experiment/`): a ReactPHP HTTP server with the
IO wait hook of the earlier layout pointed at the loop through a 100-line extension (`reactio.so`).
Rerun on the current build, against the same Symfony app, `worker.concurrency 64`
and the matching ReactPHP server, `wrk -t2 -c64 -d8s`, controller with a 20 ms
wait. Requests per second, relative to the ReactPHP server in the same run:

| Run | ReactPHP loop + hook | core scheduler, one kernel for all requests | core scheduler, one kernel per slot |
|---|---|---|---|
| Postgres wait, 20 ms | 1.00 (1820/s) | 1.04 | 0.95 |
| `usleep` 20 ms, no DB | 1.00 (2022/s) | 0.94 | 0.99 |

All three at 64 concurrent requests, one process. With only 16 slots against 64
clients the core scheduler was limited by its slots (0.40 and 0.29 of the
ReactPHP figure): that is slot count, not scheduler cost. A trivial worker
(`echo "ok"`) with `worker.concurrency = 16` served 8717 requests/s against 16274
with `worker.concurrency = 1`: the scheduler costs about half of a trivial
request's capacity per child. [run, `wrk`, the three in one run each]

**The shared-kernel numbers must not be read as a result for the shared kernel.**
`who.sh` (32 concurrent requests to `/whoami`, which reads the kernel's current
request): ReactPHP server with one kernel: 0 of 32 saw its own request; core
scheduler with one kernel: 0 of 32; core scheduler with a kernel per slot: 32 of
32. A single Symfony kernel keeps the current request in `RequestStack` and in
services: it is not safe for overlapping requests, in either scheduler. The
throughput of the shared setups is that of a wrong program. [run]

Verdict: the two schedulers are equivalent in throughput at equal concurrency (the
differences are within the noise of the machine); the isolation of services, not
the scheduler, decides whether the application is correct.

## 4. Symfony Runtime and Doctrine DBAL, per request

`FpmWorkerRuntime` (a `SymfonyRuntime` subclass whose runner loops on
`php_worker_handle_request()`), a Symfony 7.4 app, Doctrine DBAL `pdo_pgsql`, a
`ResetInterface` service counting resets, `worker.concurrency = 16`. `probe.sh`:
16 concurrent requests in 3 rounds, each request sets a marker, waits, and reports
what the services say.

| Setup | Requests that saw only their own state | Connections |
|---|---|---|
| a kernel per slot (booted when a slot is first used), `reset()` at the end of each request | 48 of 48 | 16 distinct, 16 backend pids |
| one kernel, `reset()` after each request | 0 of 48 | 1 connection object used by up to 16 requests (11 backend pids seen), reset while others still ran |

The second setup is wrong for the same reason as in section 3: `reset()` is for
one request at a time. A kernel per slot worked with Doctrine and with
`ResetInterface` services without changes to the application. [run]

Not tested: Doctrine ORM unit of work with entities across a wait (the app has
entities; the probes did not use them) [unverified]; opcache JIT.

## 5. xdebug and pcov (code coverage) in worker mode

Run 2026-12-13, NTS debug build, not ZTS. Neither released extension builds against
this tree (xdebug 3.5.3, pcov 1.0.12), so both were built from their current master
with build-only changes: the version gate raised for xdebug, a header path changed,
and `-std=c99` removed from pcov's `config.m4` because the engine now needs C11 [run].
New Relic was not tested.

| Extension | `worker-*.phpt` result | Note |
|---|---|---|
| xdebug (develop, coverage, debug modes, no client connected) | 81 pass, 2 fail | one failure is `worker-io-mail`, which fails only because xdebug rewrites the warning text in the expected output; the other was the idle-accounting defect, since fixed [run] |
| pcov (enabled) | 82 pass, 1 fail | the failure was the idle-accounting defect, since fixed [run] |

Both extensions load and run in a worker child with no crash or signal [run].

**Coverage is process state, not request state.** With two overlapping requests
(`worker.concurrency` 4) the start and collect window of the first request is cut by the
second: request a reported nothing and request b reported both functions, for xdebug and
pcov alike [run, probe test not kept in the tree because it asserts nothing portable]. So
code coverage and profiling with these extensions are only meaningful at
`worker.concurrency = 1`. This belongs in the user documentation for worker mode;
`rfc-material/FAQ.md` and `MIGRATING.md` do not say it yet [TODO].

Not tested: ZTS, `worker.threads`, step debugging with a client connected, the profiler
mode of xdebug, New Relic.

## What was found

| # | Finding | Where | State |
|---|---|---|---|
| D1 | A request that waits while the first request is read leaves the thread without the recorded boot state; the next request has no autoloaders | `sapi/fpm/fpm/fpm_worker.c` | fixed in handoff `fpm-worker--baseline-before-first-yield.patch`; `worker-async-baseline-burst.phpt` |
| D2 | A second owner of the IO wait hook (earlier layout) could replace the scheduler's handler silently, and the scheduler replaced it in turn | `main/network.c`, `main/php_scheduler.c` | fixed on `io-hook` and `worker-scheduler`: `php_io_wait_claim()` of the earlier layout (now a second `php_io_hooks_register()` is refused and `php_io_hooks_owner()` names the holder); `io_wait_claim.phpt`, `worker-async-hook-owner.phpt` |
| L1 | Revolt/Amp: two requests in the loop at once throw | library | not a defect here; the rule is in `IO-HOOK.md` |
| L2 | A loop's callbacks outlive the request that registered them | library, script | not a defect here; a worker script that uses a loop cancels its watchers |
| G1 | GC in one request runs other requests' destructors | engine | not changed; stated in `SUSPENSION-POINTS.md` |

### D2 as observed (before the change)

With the legacy API only (`zend_test_io_wait_handler()` on both builds):
a foreign handler installed before the scheduler started was replaced by the
scheduler (4 requests in 309 ms, overlapped, no warning); a foreign handler
installed by request 1 while four requests were in flight left the batch at 609
ms (two waves), and the next batch overlapped again because the scheduler
re-installs itself at each `php_worker_handle_request()`. [run] After the change
the first case ends with an `Error` from `php_worker_handle_request()` naming the
owner, and a late claim or `php_io_wait_set_handler()` returns false with a
warning. [run: `worker-async-hook-owner.phpt`]

## Not verified

- ext-ev and ext-uv as Revolt drivers (build failed, see above).
- ext-swoole and ext-swow next to the hook. Only their documented behaviour (own
  coroutine stacks, own function hooks) was considered; nothing was installed.
- The Scheduler ABI of php-src PR 22561 with a registered scheduler. Read from
  `Zend/zend_async_API.c` (one scheduler per process; a second registration
  warns); not built together with the worker mode.
- Amp inside a `Fiber` per request with several requests at once.
- Doctrine ORM entities across waits; JIT.
- Behaviour under ZTS with the hook (the debug build asserts when a second thread
  installs a different handler; not exercised with ownership).
- Everything above ran on one machine, one build, once or a few times.
