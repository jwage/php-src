# How this branch could be split into proposals

The branch is one piece of work so that each part is tested together. For
review it is three independent proposals, each useful without the next. They
build on each other in this order; a later one never changes an earlier one's
public behaviour.

| # | Proposal | What it adds | Needs | Value without the next one |
|---|---|---|---|---|
| 1 | **IO wait hook** (core only, no SAPI) | `php_io_wait_handler`, `php_io_wait()`, `php_io_wait_can_yield()`, `php_pollfd_for_yielding()`, `php_offload_run()` (`main/php_network.h`, `main/php_offload.h`, `main/offload.c`); the call sites in streams, sockets, `proc_open`, DNS, `flock`, curl, pgsql, pdo_pgsql, openssl, mysqli, ftp, soap and the other extensions listed in `EXTENSION-STATUS.md` | nothing | A userland event loop or another SAPI (FrankenPHP, a ReactPHP/Swoole style server) can run other work while one request waits. With no handler installed every call behaves as before. |
| 2 | **Per-request state hooks, worker lifecycle and the scheduler** (all in `main/`, no SAPI) | `php_request_state_register()` (one entry per piece of state: suspend, resume, reset), `php_request_context_*` and `php_request_state_reset()`, with the entries of the core and of every module (session, output buffering, headers, ini, shutdown functions, autoload, assert, spl, syslog, gettext); `php_worker_*` (begin, end, abort of a request in a script that serves many); `php_scheduler_*` (`main/php_scheduler.{c,h}`: the run queue of fibers, park and resume on a descriptor or deadline, the handler behind the IO wait hook, per PHP thread, with `php_scheduler_ops` supplied by the SAPI). About 2,200 lines of C in six files (`php_request_context.c` 866, `php_scheduler.c` 593, `php_worker.c` 207, and their three headers, 520; 2,186 in all, counted on `fpm-async`) | 1 (the scheduler is the first user of the hook); the registry and `php_worker_*` work alone for worker mode | A SAPI can set one request aside and resume another, reset between requests in a worker, or run several requests per thread by supplying a few callbacks (accept a request, run it, end it) instead of writing its own loop. |
| 3 | **FPM worker mode and async worker mode** | `worker.script`, `php_worker_handle_request()`, `worker.concurrency`, FPM's side of the scheduler in `fpm_worker.c` (the accept loop, a slot's FastCGI connection, the 5 second limit for a silent connection, scoreboard and access log at a request's end; about 330 lines of `php_scheduler_ops` callbacks), FastCGI changes for several requests per connection set, the tests under `sapi/fpm/tests/worker-*` | 1 and 2 | The user-facing feature. With `worker.threads` (ZTS builds only) each child can also run several PHP threads; threads belong to this proposal, not a fourth one: they need only the worker script loop, the per-thread scheduler and the scoreboard changes, and refuse to start on NTS builds. |

Docs that go with each part: 1 `IO-HOOK.md`, `BLOCKING-IO.md`, `EXTENSION-STATUS.md`,
`EXTENSION-AUTHORS.md`; 2 `ISOLATION.md`, `MIGRATING.md`, `REQUEST-CONTEXT.md` (including "The scheduler" and "Porting a SAPI"); 3 `README.md`,
`FAQ.md`, `THREAT-MODEL.md` (threads included), `BENCHMARKS.md`, `reactphp-experiment/`.
Across the proposals: `RELATION-TO-OTHER-WORK.md` (Io\Poll, the Scheduler ABI RFC, True Async, ext-parallel, Fibers, FrankenPHP) and `SUSPENSION-POINTS.md` (every place a request can be set aside, with tests).

## Size of the change

Measured against the merge base `a994c624f0` (php-src master when the work began),
on `fpm-async`:

```sh
git diff --shortstat a994c624f0 fpm-async   # 241 files changed, 21003 insertions(+), 239 deletions(-)
```

| Where | Files | Lines added | Lines removed |
|---|---:|---:|---:|
| `sapi/fpm/` (of which tests 104 files / 8,253 added; docs 26 files / 2,824 added; the rest, 18 files, is C in `fpm/`, `config.m4` and `www.conf.in`) | 148 | 13,258 | 37 |
| `main/`, `Zend/`, `ext/` (88 files) and `configure.ac`, `win32/`, `NEWS`, `UPGRADING*` (5 files) | 93 | 7,745 | 202 |

Of the 93 files outside `sapi/fpm/`: 8 are the new core files (the hook's helper
threads, the request registry, the scheduler, the worker lifecycle; 2,696 lines
added, none removed), 26 are per-extension request-state entries (1,529 added, 2
removed), 25 are extension call sites of the IO hook (1,589 added, 146 removed), 10
are `main/` network, stream and poll call sites, 6 are `Zend/` (ini and autoloader
state), 6 are `zend_test` helpers; the other 12 are FastCGI, `main.c` and output changes in `main/` (5), two tests under `ext/` (2), `NEWS` and `UPGRADING*` (3) and build files (2). No file is touched by a mechanical sweep: the
per-extension changes are additions, a few dozen lines each.

A figure of "2,227 files" for this branch is a measuring error: it is what
`git diff master fpm-async` prints in a clone whose local `master` is older than the
merge base (2,577 commits behind it when checked), so it counts php-src's own
changes in the meantime. Compare against `a994c624f0`, or fetch and compare against
the up-to-date upstream master.

## Order and risk

1 is the one with the widest reach (the hook's call sites are spread over `main/` and many extensions) and the least
visible effect, so it is the one to propose first and on its own merits: no
behaviour change unless a SAPI installs the handler. 2 touches module request
state and needs the most review per line; the scheduler in it has no FastCGI and is
reviewable on its own header, with FPM as its first user. 3 is large but contained in
`sapi/fpm` plus `main/fastcgi.*`.

## What each part is tested by

- 1: the `ext/zend_test` hook tests and the extension tests that wait on IO
  with a handler installed; the FrankenPHP port uses it without FPM.
- 2: the session, ini and request-state tests, the `request_state_conformance` test, including per-request sessions
  with user save handlers.
- 3: the 98 `worker-*.phpt` tests (counted on `fpm-async`; 20 of them need a ZTS build for `worker.threads` and 9 more need ZTS and ext-parallel), ASAN/UBSAN runs, the FastCGI parser fuzzing
  and the fault-injection tests (killed child, `max_requests` with requests in
  flight).

## Known limits to state up front

CPU-bound code and extensions that block inside their own library calls do not
yield. Shared services that keep per-request state in objects are not isolated
between overlapping requests; frameworks need one instance per request in
flight (see `ISOLATION.md`). The FrankenPHP port is a prototype outside this
repository.
