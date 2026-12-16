# How this branch could be split into proposals

The branch is one piece of work so that each part is tested together. For
review it is three independent proposals, each useful without the next. They
build on each other in this order; a later one never changes an earlier one's
public behaviour.

| # | Proposal | What it adds | Needs | Value without the next one |
|---|---|---|---|---|
| 1 | **IO operations on the API of pull request 23997** (core only, no SAPI) | The lifted core (`php_io_op`, `php_io_run()`, provider, deadlines, wrappers; branch `topic/io-hook`, PR 1); our additions (`php_io_hooks_ext_register()`, `php_io_can_yield()`, helper-thread pool; `topic/io-additions`, PR 14); and call-site branches on that API: streams (3), files (15), sockets (16), DNS (17), processes (18), time and select (19), ftp (20), curl (21), pgsql (5). `topic/io-all` merges them for CI | nothing | A userland event loop or another SAPI (FrankenPHP is a second consumer, a prototype outside this repository) can run other work while one request waits. With no provider installed every call behaves as before. |
| 2 | **Per-request state hooks, worker lifecycle and the scheduler** (all in `main/`, no SAPI) | `php_request_state_register()` (one entry per piece of state: suspend, resume, reset), `php_request_context_*` and `php_request_state_reset()`, with the entries of the core and of every module (session, output buffering, headers, ini, shutdown functions, autoload, assert, spl, syslog, gettext); `php_worker_*` (begin, end, abort of a request in a script that serves many); `php_scheduler_*` (`main/php_scheduler.{c,h}`: the run queue of fibers, park and resume on a descriptor or deadline, the IO provider, per PHP thread, with `php_scheduler_ops` supplied by the SAPI). The scheduler registers as an IO provider (`php_io_hooks_ext_register()`) and unwinds an aborted request with an uncatchable exception. About 2,200 lines of C in six files when last counted on the earlier layout (not recounted) | 1 (the scheduler is the first provider); the registry and `php_worker_*` work alone for worker mode | A SAPI can set one request aside and resume another, reset between requests in a worker, or run several requests per thread by supplying a few callbacks (accept a request, run it, end it) instead of writing its own loop. |
| 3 | **FPM worker mode and async worker mode** | `worker.script`, `php_worker_handle_request()`, `worker.concurrency`, FPM's side of the scheduler in `fpm_worker.c` (the accept loop, a slot's FastCGI connection, the 5 second limit for a silent connection, scoreboard and access log at a request's end; about 330 lines of `php_scheduler_ops` callbacks), FastCGI changes for several requests per connection set, the tests under `sapi/fpm/tests/worker-*` | 1 and 2 | The user-facing feature. With `worker.threads` (ZTS builds only) each child can also run several PHP threads; threads belong to this proposal, not a fourth one: they need only the worker script loop, the per-thread scheduler and the scoreboard changes, and refuse to start on NTS builds. |

Docs that go with each part: 1 `IO-HOOK.md`, `BLOCKING-IO.md`, `EXTENSION-STATUS.md`,
`EXTENSION-AUTHORS.md`; 2 `ISOLATION.md`, `MIGRATING.md`, `REQUEST-CONTEXT.md` (including "The scheduler" and "Porting a SAPI"); 3 `README.md`,
`FAQ.md`, `THREAT-MODEL.md` (threads included), `BENCHMARKS.md`, `reactphp-experiment/`.
Across the proposals: `RELATION-TO-OTHER-WORK.md` (Io\Poll, the Scheduler ABI RFC, True Async, ext-parallel, Fibers, FrankenPHP) and `SUSPENSION-POINTS.md` (every place a request can be set aside, with tests).

## Size of the change

Measured on 2026-12-14, three-dot diff of `fpm-async` against the merge base `a994c624f0`
(php-src master when the work began):

```sh
git diff --shortstat upstream-base...fpm-async   # 421 files changed, 42976 insertions(+), 499 deletions(-)
```

| Where | Files | Lines added | Lines removed |
|---|---:|---:|---:|
| `sapi/fpm/` tests | 151 | 12,867 | 1 |
| `sapi/fpm/` other (C, docs, `config.m4`, `www.conf.in`) | 19 | 2,762 | 47 |
| Tests outside `sapi/fpm/` | 120 | 7,275 | 0 |
| Code, build files and docs outside `sapi/fpm/` | 131 | 20,072 | 451 |

The IO layer alone (`topic/io-all` against the base): 152 files, 17,857 added, 400 removed.
"Tests" means a path containing `tests/` or ending in `.phpt`. The figures of the earlier
layout (241 files, 21,003 added) no longer apply. A figure of "2,227 files" for the earlier
branch was a measuring error (a diff against a local `master` that was thousands of commits
behind the merge base); compare against `a994c624f0` or the up-to-date upstream master.

## Order and risk

1 is the one with the widest reach (the hook's call sites are spread over `main/` and many extensions) and the least
visible effect, so it is the one to propose first and on its own merits: no
behaviour change unless a SAPI installs a provider. 2 touches module request
state and needs the most review per line; the scheduler in it has no FastCGI and is
reviewable on its own header, with FPM as its first user. 3 is large but contained in
`sapi/fpm` plus `main/fastcgi.*`.

## What each part is tested by

- 1: the C test provider in `ext/zend_test` (`io_hooks/` and the additions tests), the phpt files of each call-site branch (each runs with and without a provider), and the extension suites; the FrankenPHP port uses the API without FPM.
- 2: the session, ini and request-state tests, the `request_state_conformance` test, including per-request sessions
  with user save handlers.
- 3: the `worker-*.phpt` tests (about 120 per the worker pull request; some need a ZTS build for `worker.threads`, some also ext-parallel), ASAN/UBSAN runs, the FastCGI parser fuzzing
  and the fault-injection tests (killed child, `max_requests` with requests in
  flight).

## Known limits to state up front

CPU-bound code and extensions that block inside their own library calls do not
yield. Shared services that keep per-request state in objects are not isolated
between overlapping requests; frameworks need one instance per request in
flight (see `ISOLATION.md`). The FrankenPHP port is a prototype outside this
repository.
