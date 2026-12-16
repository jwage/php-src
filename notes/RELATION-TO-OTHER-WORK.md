# Relation to other work

This page says how the FPM worker mode, the scheduler and the IO provider API
relate to work that already exists in php-src or around it, and what this work
deliberately does not do. It is written for reviewers who ask "does this overlap
with X?".

How to read the claims. Each one is one of:

- **[code]** checked in this tree (paths are relative to the repository root and
  resolve on the `fpm-async` branch; this branch holds documents only).
- **[source]** read on the linked public page or pull request on 2026-12-12. These
  pages change; check the link before relying on a state or a number.
- **[unknown]** not checked, not tested, or not decided. Listed again at the end.

Links to other pages in this directory (`IO-HOOK.md`, `ISOLATION.md`, ...) resolve
on `fpm-async`, not on this branch.

## Summary

| Work | What it is | Overlap with this work | What this work does about it |
|---|---|---|---|
| `Io\Poll` and `main/poll/` (Polling API RFC) | Readiness polling: epoll, kqueue, event ports, WSAPoll, poll backends, internal C API and a userland API | Both wait for descriptors. The IO provider takes typed operations (poll is one); `Io\Poll` is a backend API | Does not replace it. Makes `Io\Poll\Context::wait()` yield under the hook for two backends (below) |
| php-src PR 22538, signal handlers before restarting syscalls | Engine change so PHP signal handlers run before an interrupted syscall is restarted | A runtime that suspends in IO needs signals handled at the wait | Not used, not required by the code here. Interaction with signals during waits is [unknown] |
| Upstream "IO hooks" work (php-src PR 23997) | A draft pull request with an RFC page (`wiki.php.net/rfc/io_hooks`, read 2026-12-13) | Same problem; this work is built on its API | See `PR23997-COMPARISON.md` and `UPSTREAM-SYNC.md` |
| Scheduler ABI RFC and php-src PR 22561 | Engine notification points so an extension can register a scheduler for coroutines | Both put a scheduler between the engine and IO | `main/php_scheduler.c` is a separate, SAPI-neutral scheduler that does not use that ABI. Whether they can share code is [unknown] |
| RFC "Request lifecycle hooks for SAPIs with a worker mode" (Under Discussion) | Two optional module hooks, `request_begin` and `request_end`, and engine functions `php_request_begin()` / `php_request_end()` for SAPIs that run many requests in one script | Both reset per-request state between requests of a worker; session, filter and standard code is touched by both | Mapped point by point, with the conflict points and verification limits, in `RELATION-TO-REQUEST-LIFECYCLE-HOOKS.md`. No contact made |
| True Async RFC (canceled) and its engine API RFC | Userland coroutines, scopes, cancellation, reactor | Overlap only in goal (many requests per process) | No userland API, so none of its API questions apply here |
| ext-parallel | Threads with their own engine, ZTS | Different mechanism (threads, not fibers) | Tested alongside: a request can hand blocking work to a thread and poll for it |
| Fibers | Engine fibers (PHP 8.1) | The scheduler runs each request in a fiber context | Uses the engine's fiber switch from C; adds no PHP-visible fiber API |
| FrankenPHP | Go server embedding PHP, worker mode | Same worker idea; a port of the hook exists outside this repository | Documented in `FAQ.md` and `BENCHMARKS.md`; the port is not part of this tree |
| Swoole | PHP extension with its own coroutine runtime | Same goal of overlapping waits | Not compared here [unknown]; see the end |

## Io\Poll and the Polling API

What exists. The base of this work (`a994c624f0`) already contains
`main/poll/` with the backends `epoll`, `kqueue`, `eventport`, `poll` and
`wsapoll`, and `ext/standard/io_poll.c` with `Io\Poll\Context` [code]. It is the
accepted Polling API RFC, [wiki.php.net/rfc/poll_api](https://wiki.php.net/rfc/poll_api) [source];
the implementation was proposed as php-src PR 19572 ("Streams Poll API"), which
GitHub reports as closed and not merged, so the code in the tree may have
arrived another way [source, unknown].

What this work does not do: it does not build on it. The scheduler waits with
`php_poll2()`, a thin wrapper over `poll(2)` declared in `main/php_network.h`
(`main/php_scheduler.c`, in `php_scheduler_io_wait()` and in the main loop) [code].
Nothing under `main/php_scheduler.c`, `main/offload.c` or `sapi/fpm/fpm/` calls the
`php_poll_*` context API [code, checked by search]. The reasons are not written
down by the original author of the code [unknown]; one visible difference is that
the hook passes plain `struct pollfd` arrays and the request is suspended while it
waits, which `Io\Poll`'s context object (add, modify, wait on a set that lives
across calls) does not do.

What this work changes in it (4 files, 54 lines added, 2 removed against the base
[code]): when a provider is installed and the caller can give way
(`php_io_can_yield()`), `Io\Poll\Context::wait()` waits through
the provider instead of blocking the child (on `topic/fpm-worker` and above; `REVIEW-DEFERRED.md` D5 says the opposite and is not reconciled).

- **epoll backend**: the wait is made on the epoll descriptor itself (readable when
  events are pending) through the handler, then the pending events are fetched
  without waiting (`main/poll/poll_backend_epoll.c`).
- **poll backend**: waits through `php_poll_yield_wait()`; with no descriptors it
  sleeps through the handler instead of `nanosleep()` (`main/poll/poll_backend_poll.c`).
- `php_poll_yield_wait()` (`main/poll/poll_core.c`) repeats the handler call until
  the deadline when the handler returns early. Not available on Windows (`#ifndef PHP_WIN32`).
- **kqueue, event ports, WSAPoll**: not changed, so they still block the whole
  child. Untested here [code, BLOCKING-IO.md].
- Test: `sapi/fpm/tests/worker-io-io-poll.phpt` (epoll and poll backends, an event
  and a timeout, other request served meanwhile; Linux only).

Open question for review: whether the hook should be expressed with the poll
context API rather than `struct pollfd`. Not decided [unknown].

## The IO hooks work and signals (php-src PR 22538)

What is public [source]: the mailing-list thread "Concurrency Support in the PHP
Engine" mentions IO hooks work in progress, with TLS-related changes and
php-src PR 22538 ("Execute signal handlers before restarting syscalls", open as a
draft on 2026-12-12) named as a prerequisite. No RFC page for IO hooks was found.
The details of that design are [unknown] to this work, so nothing here claims
compatibility with it.

What this branch has [code]: the typed-operation API of php-src PR 23997 (`php_io_run()`, a provider
installed per thread with `php_io_hooks_register()`), our additions (`php_io_hooks_ext_register()`,
`php_io_can_yield()`, `php_io_hooks_owner()`), and a helper-thread pool
(`php_offload_run()`, `php_offload_run_copy()`) for calls that cannot be polled.
With no provider installed each call falls back to the call it replaced. The
contract is in `IO-HOOK.md`; the list of places that use it is
`SUSPENSION-POINTS.md`.

Signals: the scheduler's own wait ignores `EINTR` and goes on
(`main/php_scheduler.c`, main loop). Whether a PHP signal handler (pcntl) runs on
time while a request is parked is not tested by any test in `sapi/fpm/tests/`
[code, checked by search] and is [unknown]. A change like PR 22538 would be needed
to say anything stronger.

## The Scheduler ABI RFC and php-src PR 22561

What is public [source]: the RFC "Concurrency Support in the PHP Engine"
([wiki.php.net/rfc/async_scheduler_abi](https://wiki.php.net/rfc/async_scheduler_abi), draft v0.9 when read)
and php-src PR 22561 ("Zend async Scheduler ABI", open on 2026-12-12). It adds engine
notification points so one extension can register a scheduler; it adds no PHP
classes, functions or syntax, and leaves IO blocking. Its changed-file count
differed between readings (100 files in earlier notes, 142 on 2026-12-12), so treat
the size as moving.

How the two differ [code, source]:

- The scheduler here (`main/php_scheduler.c`, 593 lines) is a plain C module. A SAPI
  supplies `php_scheduler_ops` and calls `php_scheduler_init()`,
  `php_scheduler_handle_request()` and `php_scheduler_abort()`. It does not register
  with, or require, anything in the ABI.
- It runs one request per fiber context it creates itself and switches with
  `zend_fiber_switch_context()`; it sets `EG(active_fiber)` to NULL in the request
  (`php_scheduler_execute()`).
- It also handles things the ABI RFC does not claim: the FastCGI read of the
  request inside the fiber, `max_execution_time` per slice, the response flush,
  unwinding requests when the script ends.

What is not known [unknown]: whether this scheduler could be written as a scheduler
registered through the ABI; whether both could be active in one process (no test
tries); which of the two should own the "switch on IO wait" step if the ABI
lands. Per-request state is a related but different mechanism: this work uses a
registry with suspend, resume and reset per entry (`main/php_request_context.h`);
the ABI offers a per-coroutine storage keyed by id. How they would meet is not
designed.

## Notes of 2026-12-13

- **php-src PR 22561 is the Scheduler ABI.** The pull request "Zend async Scheduler ABI",
  created 2026-07-02, open when read, belongs to the RFC "Concurrency Support in the PHP
  Engine" [source: the PR page and the RFC page, read 2026-12-12]. Its file count and size
  are as stated by those pages on the day read (100 and 142 files in two readings) and are
  not re-measured here.
- **PR 22538** ("Execute signal handlers before restarting syscalls", open draft when read)
  [source, read 2026-12-12]. Its description is the only public statement about IO hooks
  that was found; this work did not read its code.
- **PR 23997** ("IO hooks PoC", draft, Poll API additions, IO hooks and a Ring): read and compared in [`PR23997-COMPARISON.md`](PR23997-COMPARISON.md). In short: typed operations behind a per-request provider, covering sockets, curl, sleep, `proc_open`, DNS and more; it does not hook pgsql, pdo_pgsql, ftp, session files or `mail()`, has no helper-thread offload and no can-yield query. Update 2026-12-14: our IO layer was rebuilt on its API (core lifted at the pinned commit, our call sites written on it, our additions in a separate layer, the scheduler registered as a provider); see `UPSTREAM-SYNC.md` and `BRANCHES.md`. The pull request was a draft when last read (2026-12-13); it has not been re-read since.
- Whether other IO hook work exists beyond what is public is not known to this work [unknown]. It feeds the contacts in `rfc/00-submission-plan.md` and the "Relationship" sections of the drafts.

## True Async

The True Async RFC is marked canceled on its wiki page (version 1.7, voting not
held) [source: [wiki.php.net/rfc/true_async](https://wiki.php.net/rfc/true_async)]. Its separate engine API RFC and php-src
PR 19142 were not merged [source]. This work shares the goal that several requests
make progress in one process, and shares none of its proposed userland surface
(coroutines, scopes, cancellation, awaitables, new keywords or functions). The
objections raised against it that concern shared global state while a request is
suspended do apply here; the answer given is `ISOLATION.md` (what is switched,
what is shared, generated from the registry) and `THREAT-MODEL.md`, and the
explicit list in `SUSPENSION-POINTS.md`.

### TrueAsync, built and run (2026-12-13)

Built and run on macOS (arm64, NTS debug, no io_uring), small scripts, not benchmarks. Labels:
[ran] executed here, [read] read in source only, [unverified] not checked.

**Builds and tests**

- The core branch `async-core-io` (`834811f2d8`, 2026-10-01) builds and passes its 61 scheduler
  ABI tests, but the extension at `main` (`4dabad8778`) does not compile against it. The
  extension pins `async-core-io-2026-10-13-9` (`0cea21ffd4`); everything else used that
  core [ran].
- Pinned core: `ext/test_scheduler` 115 of 115 pass; core IO hook and poll tests 143 pass,
  1 fail (`poll_signal_handle_exec.phpt`, not investigated), 38 skip [ran].
- Extension suite: 2020 pass, 93 fail, 109 skip, 4 xfail of 2226. 60 failures are
  `fs_watcher` (unsupported on macOS), the rest are Poll-queue versus Ring differences
  (mostly "Concurrent access to a stream", which its README lists as a limit). None is in
  scheduler, await, scope, channel, gc or context [ran]. Not the CI configuration (Linux,
  ZTS, io_uring).

**Which waits overlap inside one script** (a ticker coroutine shows overlapped or blocked) [ran]

| Overlaps | Blocks everything |
|---|---|
| delay, sleep, usleep, socket reads, curl, `file_get_contents` over http, `exec`, `shell_exec`, `proc_open`, `popen`, `stream_select`, mysqli, pdo_mysql | `gethostbyname` (serial), `flock`, regular-file read and write, sqlite busy timeout, CPU loops |

DNS and regular files are what its Ring is meant to take on Linux; that was not checked
without the Ring [unverified].

**State between coroutines.** Coroutines of one script share the output-buffer stack,
`ini_set` values, error handlers, rng, cwd, `$_SERVER`, `$_GET`, `error_get_last()`,
`$GLOBALS` and statics [ran]. This work isolates per request instead. They are different
layers: coroutines inside one request against requests inside one process.

**Server use.** No FPM, FastCGI or worker integration exists in the extension. Under
`php -S`, three 200 ms waits inside one request overlap (about 205 ms) but four concurrent
requests took 0.87 s, served one at a time [ran].

**As an ABI provider.** A 278-line throwaway provider (10 of 22 slots; a fiber per
coroutine, a poll loop shaped like `php_scheduler.c`, per-coroutine state swap) ran five
overlapping 100 ms waits in 101 ms and woke an fd wait [ran]. It does not use
`php_io_hooks_ext_register()` (our IO API and their ABI header are on different branches), would
not pass the core's 115 tests and leaves a 16-byte debug-build leak. A provider passing
those tests is about the size of the reference (about 2,200 lines) [read].

Mapping of the six notifications [read]: launch to the worker script as main coroutine;
enqueue to slot start and poll ready; suspend to `php_scheduler_io_wait`; foreign fiber
declined; defer is new code (no microtask queue here); shutdown to ending one request.
Kept in such a layering: the poll loop, slots, SAPI ops, the request-state registry swapped
at the provider's switch points. Changed: the engine behaves differently while a provider
is active (GC runs in a coroutine, `pcntl_fork` throws), one provider per process (so not
together with `true_async`), our `zend_bailout` unwind would become graceful cancellation.

Conclusion for this work: possible as a mechanism, not worth replacing `php_scheduler.c`.
If the ABI lands, a thin provider in front of the same loop, slots and registry is the
route.

**IO hooks compared** [read; ran where noted]. Theirs: typed completion operations (poll,
read, write, getaddrinfo, waitpid, fsync and others) with queues and a Ring, and an
edge/level registration layer; a second user of one stream gets an Error. Ours: a
`poll()`-shaped readiness handler, a named owner claim, an offload thread pool, polling
for `flock` and `waitpid`; it also covers pgsql, ftp and FastCGI, which theirs does not
[read]. They use different APIs at the same call sites, each allows one owner per process
with different objects, and readiness differs from completion. The only merge path found
is making our handler a provider of their hook, which would make this work depend on that
hook PR as well as the ABI PR.

**Not verified:** everything on Linux, with ZTS or with the Ring; pgsql, TLS and ftp under
the extension; FPM with the extension; a provider linked against our real hook API; our own
rows in the comparison were taken from these notes and not re-run.

## ext-parallel

ext-parallel (third party, ZTS only) runs a closure in a thread with its own
engine. It is a different tool from fibers: it runs PHP in parallel, it does not
make waits overlap. The two compose: a request that must run blocking code
(`ldap`, `password_hash()`) can hand it to a thread and poll `$future->done()`
with `usleep()`, which yields through the hook. This is tested with ext-parallel
master `f8b0003` in nine `sapi/fpm/tests/worker-parallel-*.phpt` tests [code];
`BLOCKING-IO.md` ("Running blocking code in parallel threads") has the rules and the
measured cost. `Future::value()`, `Channel::recv()` and a blocking
`Events::poll()` block the whole child (test: `worker-parallel-blocking-wait.phpt`).

## Fibers

The scheduler uses the engine's fiber contexts from C. It adds no PHP function,
class or ini setting for fibers [code]. Two things follow:

- A fiber switch is refused while the engine has blocked switching (tick functions,
  pcntl signal handlers, and after fiber shutdown); a wait made there does not
  yield but waits like `poll()` (`php_scheduler_io_wait()` checks
  `zend_fiber_switch_blocked()`) [code].
- A request that itself uses userland `Fiber` objects and waits inside one: not
  covered by any test in `sapi/fpm/tests/` [code, checked by search]. Whether it
  works is [unknown]. Libraries built on fibers (Revolt, Amp, ReactPHP) inside a
  request are likewise [unknown].

## FrankenPHP

`FAQ.md` states the difference: worker mode in FrankenPHP is one request at a time
per thread, this work can overlap requests in a child. The IO hook and the scheduler
are in `main/` and do not mention FPM (`REQUEST-CONTEXT.md`, "Porting a SAPI"). A
port of the hook to FrankenPHP exists as a prototype outside this repository, and
`BENCHMARKS.md` has rows measured with it; its code is not reviewable here and
those rows describe a prototype [source: `RFC-SPLIT.md`, `BENCHMARKS.md`]. FrankenPHP's own work on
request lifecycle hooks for worker SAPIs is a separate proposal; how it relates to
the registry here is [unknown] to this page.

## Swoole and other runtimes

`README.md` lists Swoole, RoadRunner, ReactPHP, AMPHP and FrankenPHP as existing
ways to overlap waits, all of which ask the application, stack or deployment to
change; the aim here is a path through PHP-FPM that keeps them. Only FrankenPHP and
ReactPHP are measured in `BENCHMARKS.md`. Swoole, RoadRunner and AMPHP were not
measured, and no claim about their behaviour or compatibility is made here
[unknown].

## What this work does not do

- No userland async API: no `async`, `await`, `spawn`, coroutine, promise, scope or
  cancellation function or class, and no new syntax [code: the only new PHP
  function outside tests is `php_worker_handle_request()` in
  `sapi/fpm/fpm/fpm_main.stub.php`, available in the FPM SAPI only; the other new
  stubs are `zend_test_*` helpers in `ext/zend_test/test.stub.php`; the new
  settings are FPM pool directives (`worker.*`), not php.ini entries].
- No change to behaviour when the feature is unused: with no handler installed
  every hooked call behaves as before, and pools without `worker.script` are
  classic FPM. The cost of the unused path has not been measured on a quiet
  machine yet [unknown; listed as open work].
- No preemption: CPU-bound code and libraries that do their own IO still block the
  child (`BLOCKING-IO.md`).
- No isolation of application state between overlapping requests: frameworks that
  keep "the current request" in shared services are not safe as they are
  (`ISOLATION.md`, "Frameworks"; measured, 0 of 300 requests saw their own).
- No hosting of mutually untrusted code in one child (`THREAT-MODEL.md`).
- No Windows support: FPM does not exist there [code]; `php_poll_yield_wait()` and
  parts of the hook are `#ifndef PHP_WIN32` [code].

## Unknowns collected

1. Whether the hook should be expressed through the `php_poll_*` context API.
2. Behaviour of kqueue, event ports and WSAPoll backends of `Io\Poll` under the hook.
3. Timely PHP signal handling while a request is parked (PR 22538 territory).
4. Compatibility with the shape of the upstream IO hooks design.
5. Whether this scheduler can run on the Scheduler ABI, or alongside it.
6. Userland `Fiber` use and fiber-based libraries inside a request.
7. Behaviour against Swoole, RoadRunner and AMPHP in the same process or pool.
8. The cost of the unused path (no handler) against a stock build.
9. The exact merge state of PR 19572 and whether the Polling API code in the base
   came from it.
