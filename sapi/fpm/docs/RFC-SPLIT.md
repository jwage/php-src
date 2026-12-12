# How this branch could be split into proposals

The branch is one piece of work so that each part is tested together. For
review it is three independent proposals, each useful without the next. They
build on each other in this order; a later one never changes an earlier one's
public behaviour.

| # | Proposal | What it adds | Needs | Value without the next one |
|---|---|---|---|---|
| 1 | **IO wait hook** (core only, no SAPI) | `php_io_wait_handler`, `php_io_wait()`, `php_io_wait_can_yield()`, `php_pollfd_for_yielding()`, `php_offload_run()` (`main/php_network.h`, `main/php_offload.h`, `main/offload.c`); the call sites in streams, sockets, `proc_open`, DNS, `flock`, curl, pgsql, pdo_pgsql, openssl, mysqli, ftp, soap and the other extensions listed in `EXTENSION-STATUS.md` | nothing | A userland event loop or another SAPI (FrankenPHP, a ReactPHP/Swoole style server) can run other work while one request waits. With no handler installed every call behaves as before. |

Docs that go with each part: 1 `IO-HOOK.md`, `BLOCKING-IO.md`, `EXTENSION-STATUS.md`,
`FAQ.md`, `THREAT-MODEL.md` (threads included), `BENCHMARKS.md`, `reactphp-experiment/`.

## Order and risk

1 is the one with the widest reach (about 40 files outside FPM) and the least
visible effect, so it is the one to propose first and on its own merits: no
behaviour change unless a SAPI installs the handler. 2 touches module request
`sapi/fpm` plus `main/fastcgi.*`.

## What each part is tested by

- 1: the `ext/zend_test` hook tests and the extension tests that wait on IO
  with a handler installed; the FrankenPHP port uses it without FPM.
  with user save handlers.
- 3: the 56 `worker-*.phpt` tests, ASAN/UBSAN runs, the FastCGI parser fuzzing
  and the fault-injection tests (killed child, `max_requests` with requests in
  flight).

## Known limits to state up front

CPU-bound code and extensions that block inside their own library calls do not
yield. Shared services that keep per-request state in objects are not isolated
between overlapping requests; frameworks need one instance per request in
flight (see `ISOLATION.md`). The FrankenPHP port is a prototype outside this
repository.
