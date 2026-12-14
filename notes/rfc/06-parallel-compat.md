# Piece 6: PHP threads started by an extension (ext-parallel) in worker mode

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/parallel-compat`
(about +1,540/-6 on top of `topic/fpm-threads`: 22 files, of which 17 are tests; the
non-test change is 52 added lines in `main/fastcgi.c`, `main/fastcgi.h` and
`sapi/fpm/fpm/fpm_main.c`; 16 `worker-parallel-*.phpt` files).

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
that passed in the run named; **pending** = not done or not known. In the body the same
tags appear inline as [verified: where], [code], [test: name], PENDING. Claims about
another project that are not verified are not in the body; they are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-13. Base `a994c624f0` (php-src master when the work began; later master commits are not merged in).
Branch `topic/parallel-compat` tip 60f04d94ca (pushed; 22 files, +1,544/-6 on top of
`topic/fpm-threads`). Integration `fpm-async` c4758cff73. Per-branch results ran at the
earlier tip 8c661afab3. ext-parallel: upstream commit f8b0003 (not a "yield" variant).
Not in the pushed tips (local commits, not pushed): `bd23809ffe` (zend_test builds on
Windows without the POSIX-only hook), `62162031a3` (C11 atomics instead of GCC builtins for the
lazy fiber page size, which the pushed patch writes with `__atomic_*`), `5815703a30` (macOS
environment access in `proc_open`). Statements about Windows and macOS rest on reading, not
on a build.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | The non-test change is 52 added lines in `main/fastcgi.c`, `main/fastcgi.h`, `sapi/fpm/fpm/fpm_main.c` | code | `git diff --stat` of the branch |
| 2 | The branch builds alone and passes: NTS `sapi/fpm/tests` 237 of 237; ZTS with `parallel.so` 271 of 271; `ext/zend_test` 177 of 178 (known failure) on both | verified | per-branch run 2026-12-13, debug builds; all 16 `worker-parallel-*` tests pass with ext-parallel |
| 3 | A foreign PHP thread does not write to the request's connection, read its FastCGI environment or use its FastCGI log in worker mode | test | `worker-parallel-*.phpt`, ZTS with ext-parallel only; skipped without it. No php-src-runnable test exists |
| 4 | Under ThreadSanitizer 15 of these tests fail at shutdown for a reason that is not a defect | verified | SIGTERM `raise()` does not end the process under TSAN, so the child waits for `process_control_timeout` = 10 s; with 1 s, 13 of 15 pass (see `05`) |
| 5 | The other TSAN failures of these tests (longjmp aborts) came from missing fiber annotations | verified | fixed by `fe7ddc82ae` in piece 5; `worker-parallel-terminate` and `-execution-time` were two of the eight tests that aborted with "can't find longjmp buf"; not re-run on c4758cff73 |
| 6 | `worker-parallel-sync.phpt` shows a documented limit | verified | a recursive OS-thread mutex is taken twice by two request fibers of one thread; TSAN reports it as a double lock; suppressed with `mutex:` in the notes' file |
| 7 | Cost: one pointer comparison on output, flush, log and environment paths in worker mode | code | classic path unchanged; not measured: pending |
| 8 | A test that does not need ext-parallel | pending | not written |
| 9 | ext-parallel maintainers agree | pending | no contact made |
| 10 | php-src CI matrix | pending | CI has never run on the fork |

## Kind of proposal, and what should actually go to php-src

Not an RFC. It is a bug fix plus tests, and most of it cannot go into php-src as it is:

- The fix is small: an FPM request (`fcgi_request`) remembers the thread that created it,
  and in worker mode a PHP thread that only holds a copy of the request's server context
  does not write to that request's connection, does not read its FastCGI environment and
  does not use its FastCGI log (`fcgi_request_is_foreign_thread()`; ZTS only). Such a
  thread's output goes to the child's stderr [code]. This is a real hazard, not only a
  compatibility nicety: the connection belongs to its own thread and can already belong to
  another client.
- All 16 `worker-parallel-*.phpt` files run an **external** extension (ext-parallel, third
  party, ZTS only [verified: working notes]) and skip without it. php-src CI does not build it, so
  those tests would never run there. **Recommended:** submit the fix with one test that does
  not need ext-parallel (not written yet, **gap**: a `zend_test` function that starts a PHP
  thread with a copy of `SG(server_context)` would do), and keep the ext-parallel tests in
  the notes or in a separate repository.
- Merge it into piece 4 or 5 as a commit of that PR rather than a proposal of its own; the
  decision is the user's.

## PR description (for the fix, if posted on its own after piece 5)

**Title:** FPM worker mode: a PHP thread that is not a request thread must not use the
request's FastCGI connection

An extension that starts PHP threads of its own can give each thread a copy of
`SG(server_context)`, which in FPM is the `fcgi_request` of the request that started it. In
worker mode that request belongs to its own thread and is reused by the next request (the
same object without concurrency, the same slot with it). A thread that then echoed output,
logged a warning, called `getenv()` or read `$_SERVER` while another request was in flight
wrote into that client's response, or read an environment that was gone or someone else's.

`fcgi_request` now records the thread that created it. In worker mode FPM treats output,
flush, the FastCGI log and the environment of a thread that is not that one as having no
client: output goes where the log goes, no FastCGI environment is loaded, and nothing is
written to the connection. Classic FPM keeps its behaviour.

Documented in `UPGRADING.INTERNALS` ("a PHP thread that an extension starts ... is not a
request thread") and `NEWS`.

Tests: the 16 `worker-parallel-*.phpt` files in the branch need ext-parallel; the test
that does not (**gap**) is to be added.

## What the ext-parallel tests show (for the discussion, not as a claim about php-src)

On a ZTS build with ext-parallel at a commit recorded in the notes, the tests cover: a
thread's blocking and yielding waits, output and logging from a thread, `max_execution_time`
inside a thread, `request_terminate_timeout`, fork and exec, reload and stop, the pool's
`php_value` and `disable_functions` applied to the extension's threads, `Sync`, `Events`,
pgsql in a thread, and a request that outlives its runtime [test:
`worker-parallel-{yield,yield-threads,blocking-wait,thread-io,execution-time,terminate,
terminate-wedge,fork,ini,state,events,sync,pgsql,offload,outlive,shutdown}.phpt`]. Full ZTS
`worker-*.phpt` with ext-parallel on the integrated tree, 2026-12-13: all 16 `worker-parallel-*`
pass; `sapi/fpm/tests` 271 of 271 on the branch alone, 245 of 245 (39 skipped) as a normal
user on c4758cff73 without it. Under ThreadSanitizer 15 of them fail at shutdown for a
diagnosed, non-product reason (SIGTERM `raise()` under TSAN plus a 10 s
`process_control_timeout`); see `05-fpm-threads.md`.

Facts for extension authors (these are in `UPGRADING.INTERNALS`): the IO wait handler acts
as `poll()` in a thread without a scheduler and `php_io_wait_can_yield()` is false there;
the wait for a result held by a thread of the extension (`Future::value()`,
`Channel::recv()`, a blocking `Events::poll()`) holds the whole child
[test: `worker-parallel-blocking-wait.phpt`]; polling `done()` with `usleep()` yields
[test: `worker-parallel-yield.phpt`]. Cost and a possible patch to the extension are in
`notes/rfc-material/BLOCKING-IO.md` and `EXTENSION-AUTHORS.md` (outside the PR).

## Backward Incompatible Changes

None for userland. In worker mode a thread that is not a request thread no longer reaches
the request's connection; output from it goes to stderr.

## Unaffected PHP Versions

Released versions and classic FPM pools are unaffected. NTS builds are unaffected (the
check is `ZTS` only).

## RFC Impact (short)

Extensions: the extension that motivates it is third party; no bundled extension changes.
SAPIs: FPM only. Platforms: Linux aarch64 ZTS. Performance: one pointer comparison on the
output, flush, log and environment paths of FPM in worker mode; the classic path is
unchanged (**PENDING: measure**; the integrated series is within noise, `BENCHMARKS.md`). Security: removes a way for a thread to write into another
client's response.

## Relationship to Io\Poll and the Scheduler ABI RFC

Not relevant to the fix itself. The tests rely on the hook acting as `poll()` in a thread
without a scheduler (`01-io-wait-hook.md`). Nothing here depends on the Scheduler ABI.

## Open Questions during discussion (to be empty at the vote)

1. The test that does not need ext-parallel does not exist yet.
2. TSAN failure at shutdown of the parallel tests: diagnosed (not a product defect); the
   test configuration needs a shorter `process_control_timeout` to pass under TSAN.
3. Whether `SG(server_context)` should be copied into threads at all is the extension's
   decision, not php-src's; the rule belongs in the extension's documentation.

## Rejected Features

None yet.

## Future Scope

A `zend_test` function that starts a PHP thread with a copy of `SG(server_context)`, so that
the rule has a test that runs in php-src CI.

## Changelog

* 2026-12-13 0.1: Initial draft (not published). Results re-verified; the TSAN shutdown
  failure is diagnosed.

## Prior discussion and how this differs

No php-src discussion or RFC of this specific fault was found [verified: no search hit in
the working notes' research of 2026-12-12; the search was of the mailing list pages that
could be opened, which is not exhaustive]. The related general discussion is of threads in
PHP, see `05-fpm-threads.md`.

## Unverified, do not use

- Any claim about how ext-parallel behaves with other SAPIs.
- That ext-parallel's maintainers agree with the approach [unverified; no contact made].
