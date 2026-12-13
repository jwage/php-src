# Piece 6: PHP threads started by an extension (ext-parallel) in worker mode

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/parallel-compat`
(about +1,540/-6 on top of `topic/fpm-threads`: 22 files, of which 17 are tests; the
non-test change is 52 added lines in `main/fastcgi.c`, `main/fastcgi.h` and
`sapi/fpm/fpm/fpm_main.c`; 16 `worker-parallel-*.phpt` files).

Tags: **[verified: where]**, **[code]**, **[test: name]**, **PENDING** as in the other
files. Claims about other projects that are not **[verified]** are not in the body.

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
`worker-*.phpt` on the integrated tree: 118 tests, 112 passed, 0 failed, 4 skipped, 1 expected
failure at that time; the expected failure was fixed afterwards
(`worker-parallel-terminate-wedge.phpt`) [code: working notes' `STATUS.md`; **PENDING:**
re-run with the final tree]. Under ThreadSanitizer these tests fail at shutdown (the exit
takes 10 s); not diagnosed.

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
unchanged **PENDING: measure**. Security: removes a way for a thread to write into another
client's response.

## Open Issues

1. The test that does not need ext-parallel does not exist yet.
2. TSAN failure at shutdown of the parallel tests, not diagnosed.
3. Whether `SG(server_context)` should be copied into threads at all is the extension's
   decision, not php-src's; the rule belongs in the extension's documentation.

## Prior discussion and how this differs

No php-src discussion or RFC of this specific fault was found [verified: no search hit in
the working notes' research of 2026-12-12; the search was of the mailing list pages that
could be opened, which is not exhaustive]. The related general discussion is of threads in
PHP, see `05-fpm-threads.md`.

## Unverified, do not use

- Any claim about how ext-parallel behaves with other SAPIs.
- That ext-parallel's maintainers agree with the approach [unverified; no contact made].
