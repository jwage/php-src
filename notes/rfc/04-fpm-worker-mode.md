# Piece 4: FPM worker mode and async worker mode (RFC)

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/fpm-worker`
(102 files, +8,028/-30 on top of `review/fpm-worker-base`: `sapi/fpm/fpm/fpm_worker.c`
1,064 lines, `main/fastcgi.c` +262/-22, 87 `worker-*.phpt` files).

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
that passed in the run named; **pending** = not done or not known. In the body the same
tags appear inline as [verified: where], [code], [test: name], PENDING. Claims about
another project that are not verified are not in the body; they are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-13. Base `a994c624f0` (php-src master when the work began; later master commits are not merged in).
Branch `topic/fpm-worker` tip dbeb2fd7fb (pushed). It depends on pieces 1 to 3. Integration
`fpm-async` c4758cff73 (all pieces, including `worker.threads` and the foreign-thread fix).
Per-branch results below ran at the earlier tip e23581758b of the same branch; the later
commits are merges of syncs and the atomic `preadv2` flag, and the tip re-verification
covers c4758cff73. Not in the pushed tips (local commits, not pushed): `bd23809ffe` (zend_test builds on
Windows without the POSIX-only hook), `62162031a3` (C11 atomics instead of GCC builtins for the
lazy fiber page size, which the pushed patch writes with `__atomic_*`), `5815703a30` (macOS
environment access in `proc_open`). Statements about Windows and macOS rest on reading, not
on a build.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | Pools without `worker.script` behave as before | test | `worker-no-handler.phpt`, `worker-outside-worker-mode.phpt`; the whole FPM suite passes on the branch |
| 2 | The branch builds alone and passes: `sapi/fpm/tests` 235 of 235 (NTS); Zend, zend_test, standard, sockets, session, curl, pgsql, pdo_pgsql, openssl, mbstring, zlib 11,397 of 11,401 with 2 known failures | verified | per-branch run 2026-12-13, debug NTS |
| 3 | On the integration tip c4758cff73: `sapi/fpm/tests` as a non-root user NTS 227 pass / 0 fail / 57 skip, ZTS 245 / 0 / 39; `Zend/tests/fibers` 122 of 122 on both; `ext/zend_test` 177 pass, 1 known failure | verified | fresh debug builds 2026-12-13. As root, 61 skip and 4 fail for root/path reasons (`gh-11086`, `uds-too-long-filename`, `worker-outside-worker-mode`, `worker-threads-nts`); they pass as a normal user |
| 4 | All `worker-*.phpt` on the NTS debug tree of the tip, with and without JIT (`opcache.jit` tracing, function): no new failure | verified | 129 to 130 run, 82 pass, 46 to 47 skip, 1 failure = the idle accounting defect below; ZTS with JIT not run |
| 5 | **Defect:** with `worker.concurrency` above 1 the child never returns to the scoreboard stage "accepting" after its last request, so `pm = ondemand` does not reap idle children and `pm = dynamic` does not trim above `max_spare_servers` | verified | reproduction at c4758cff73: ondemand with `process_idle_timeout = 1` still has 2 children after 10 s (expected 0); dynamic `max_spare_servers = 2` has 4 (expected 2). Requests are served correctly; only the accounting is wrong. A reviewed fix exists as a patch, **not on the branch**; with it the reproduction passes and the worker suite is 83 pass, 0 fail. The test `worker-gap-pm-reap` is not on the branch either |
| 6 | The claims about `pm = dynamic` and `ondemand` in "Behaviour of the process manager" below | pending | hold for requests served and for `worker.concurrency` of 1; not for reaping and trimming with a concurrency above 1 until the fix is on the branch |
| 7 | A SIGKILL of one child does not affect the requests in the siblings; `fastcgi_finish_request()` edge cases do not break neighbours; FastCGI truncation and 120 seeded corruptions, an 8 MiB body, 70,000-byte parameter names, 200 idle connections and RSTs do not crash a child; as many silent connections as `worker.concurrency` occupy every slot until they close (documented by `worker-gap-silent-clients`) | verified | `worker-gap-*` tests, run on the tip 2026-12-13; **not on the branch** (kept as a patch in the working directory) |
| 8 | Sanitizers: ASAN+UBSAN on NTS (tip 43d299b208) `worker-*` and zend_test: 263 run, 257 pass, 6 fail, zero ASAN or UBSAN reports | verified | the 6 failures are harness artifacts (5 load an `LD_PRELOAD` shim that ASAN refuses, 1 counts threads). Not run: ZTS ASAN, JIT with ASAN, LeakSanitizer |
| 9 | ThreadSanitizer on the worker tests | verified (partial) | see `05`; the 124 worker tests: 102 pass, 15 fail (13 parallel shutdown timing, 2 PostgreSQL timing under TSAN), 0 longjmp reports after the fiber annotation patch. Not rerun on c4758cff73 |
| 10 | Throughput and memory numbers | verified (single machine) | `BENCHMARKS.md`; one 14-core container, one workload; CPU-bound and hello-world rows: pending |
| 11 | Cost of classic mode (unused) | verified (partial) | `BENCHMARKS.md`; NTS only; the whole series, not this piece alone |
| 12 | Opcache restart tests flaky at 3 to 7 % under load | pending | three full runs of the worker suite on the integrated tree showed no flake; the earlier 200-run repeats did not reproduce it; unexplained |
| 13 | Windows, macOS, BSD, musl | pending | FPM does not exist on Windows; the others not built |
| 14 | php-src CI matrix | pending | CI has never run on the fork |
| 15 | Third-party extensions: xdebug, New Relic, pcov, Swoole | pending | not tested |
| 16 | Name collision of `php_worker_handle_request()` | pending | no code search done |

# PHP RFC: PHP-FPM worker mode, with optional overlapping of requests that wait for IO

* Version: 0.1
* Date: <YYYY-MM-DD>
* Author: <real name>
* Status: Draft
* First Published at: https://wiki.php.net/rfc/<slug>
* Implementation: <PR URL> (depends on pieces 1 to 3)
* Discussion thread / Voting thread: <added when known>

## Introduction

A pool can run a script once per child and keep it running. The script boots the
application and then serves one request after another:

```php
<?php
$kernel = new Kernel('prod', false);          // boots once per child

while (php_worker_handle_request(function () use ($kernel) {
    $kernel->handle(Request::createFromGlobals())->send();   // once per request
})) {}
```

```ini
[www]
pm = static
pm.max_children = 8
worker.script = /var/www/app/worker-app.php
worker.concurrency = 16        ; optional: up to 16 requests per child at once
```

With `worker.concurrency` above 1 a child serves several requests at once, one fiber per
request; a request gives way to the others only while it waits for IO that goes through the
IO provider of the thread (sockets, streams, `sleep()`, curl, PostgreSQL and the other calls listed in
the header of `www.conf.in`). Application code stays synchronous: there is no `await`, no
event loop and no new PHP API besides one function, `php_worker_handle_request()`, which
exists only in the FPM SAPI and only for the script of a worker pool.

Pools without `worker.script` are classic FPM and behave as before [test:
`worker-no-handler.phpt`, `worker-outside-worker-mode.phpt`]. nginx or Apache keep talking
FastCGI to the same pool.

### Motivation

A request that spends most of its time waiting for a database, an HTTP API or a slow client
holds a process, and its memory, for that time. Serving more such requests means more
processes. The ways to avoid that in PHP today (an extension-based runtime, an application
server, an event-loop framework) ask the application, the stack or the deployment to
change [verified: the projects' own documentation as read for the working notes; I do not
compare them further]. This proposal keeps the FastCGI deployment and the application, and
changes a pool setting.

Measurement (`BENCHMARKS.md`; scripts and raw output of the later tables are kept with it
and can be re-run; **the four-row table below comes from the first harness run and the
re-run with the committed scripts is PENDING**; one workload on one machine). One Symfony page that waits 22 ms on PostgreSQL, 14 cores, `wrk -t4 -c128`:

| server | processes x concurrency | requests/s | p50 | memory (all PHP processes) |
|---|---|---:|---:|---:|
| classic FPM | 14 | 529 | 235 ms | 536 MB |
| classic FPM | 48 | 1,119 | 110 ms | 1,364 MB |
| FPM worker (no concurrency) | 48 | 2,291 | 56 ms | 1,742 MB |
| FPM async worker | 4 x 32 | 5,385 | 23 ms | 335 MB |
| FPM async worker | 14 x 16 | 5,873 | 21 ms | 664 MB |

Where the request does not wait, the gain is small or negative: with a 0 ms wait the same
setup measured 17,244 requests/s for the worker (14 processes) and 27,875 for the async
worker; do not quote these without the re-run (**PENDING**). A CPU-bound control and a hello-world request are to be added.

### Non-goals

- No userland async API: no `async`, `await`, `spawn`, promise, scope or cancellation, and
  no new syntax. The only new PHP function is `php_worker_handle_request()` in the FPM
  SAPI [code: `fpm_main.stub.php`].
- No isolation of application state between overlapping requests: static properties,
  singletons, `define()`d constants and globals are shared by the requests of a child. An
  application has to be written for that. Measured with one shared framework kernel: 0 of
  300 requests saw their own request; with one kernel per request, 300 of 300.
- No preemption: CPU-bound code and libraries that block in their own code hold every
  request of the child.
- No Windows (FPM does not exist there). No hosting of mutually untrusted code in one pool.
- No change to pools that do not set `worker.script`.

## Proposal

### Pool directives

| Directive | Default | Meaning |
|---|---|---|
| `worker.script` | not set | Run the script once per child and pass every request of the pool to it |
| `worker.concurrency` | 1 (one request at a time), at most 1024 | Requests in flight per child. Needs `worker.script` |
| `worker.max_helper_threads` | 4, at most 64 | Helper threads for calls that cannot be polled (name lookups, pipe writes). Async mode only |
| `worker.blocking_warning_ms` | 0 (off) | Log a request that runs this long without waiting while others wait for it. Async mode only |

Pool directives, not `php.ini` entries; the names follow the existing FPM pool style.
(`worker.threads` is piece 5.)

### `php_worker_handle_request(callable $handler): bool`

Waits for a request and calls `$handler` to serve it. Returns `false` when the child has to
stop (shutdown, `pm.max_requests`, a script restart), so the loop ends. Between requests
the SAPI and output layer are active but not bound to a client: `echo` and `header()` are
harmless and nothing reaches a client.

### What is reset between requests

Superglobals, headers, output buffers, sessions, shutdown functions registered by the
request, request bodies and `ini_set()` changes are reset by the state registry (piece 2).
Objects, static variables, globals and open connections are kept. The behaviour per bundled
extension is the review in `notes/EXTENSION-STATUS.md` (reviewed by reading; exercised
where a test is named there).

### Behaviour of the process manager and signals

- **Reload and stop.** Requests in flight finish on `SIGUSR2` and `SIGQUIT` if
  `process_control_timeout` is set; the worker script is restarted on reload and on an
  opcache restart so that new code is picked up [test: `worker-reload-keepalive.phpt`,
  `worker-async-reload.phpt`, `worker-opcache-restart.phpt`, `worker-opcache-restart-siblings.phpt`;
  the opcache restart tests were intermittently failing at 3 to 7% on a loaded machine: see
  open issues].
- **`pm.max_requests`.** Counted when a response is sent. The child then stops taking
  requests, but requests already in flight finish, so a child serves up to
  `worker.concurrency - 1` more than the limit [test: `worker-async-max-requests.phpt`,
  `worker-max-requests.phpt`].
- **`request_terminate_timeout`.** In async mode a request that is waiting and has run past
  it is aborted and answered with 500; its handler is not called again, and the worker
  script is restarted once the other requests in flight are done. A request stuck in CPU
  code or in a blocking library call is not interrupted [test:
  `worker-async-terminate-once.phpt`, `worker-async-timeouts.phpt`].
- **`max_execution_time`** counts the time the request ran, not the time it waited.
- **`pm = dynamic`, `ondemand`.** A child reports itself as one unit whether it runs one
  request or several; a child that goes idle while a long request is in flight does not lose
  it [test: `worker-async-pm-dynamic.phpt`, `worker-async-pm-ondemand.phpt`]. **Known
  defect at this tip:** with `worker.concurrency` above 1 a child that has served requests
  is never counted idle, so `ondemand` does not stop it and `dynamic` does not trim
  children above `max_spare_servers`; requests are not affected. Fix written and reviewed,
  not yet on the branch (see "Verified against", claim 5).
- **Crash.** A fatal error, out-of-memory or segfault ends every request in flight in that
  child; the master starts a new one [test: `worker-async-fatal-error.phpt`,
  `worker-async-child-killed.phpt`].
- **Client behaviour.** A connection that stays silent is closed after 5 seconds; a client
  that disconnects ends its request [test: `worker-async-silent-client.phpt`,
  `worker-async-client-abort.phpt`, `worker-async-slow-reader.phpt`].
- **Status, scoreboard, access log.** The scoreboard keeps one record per child; the access
  log uses each request's own data [test: `worker-async-access-log.phpt`,
  `worker-status-ping.phpt`].
- **FastCGI.** `fcgi_set_concurrent()` and related functions in `main/fastcgi.c`: waits for a
  client are bounded, a new connection is returned before it is read, closing a connection
  does not wait for the client [test: `worker-async-fcgi-malformed.phpt`,
  `worker-async-trickle.phpt`].
- **Known limits (decided, not fixed).** Every child that has a free slot polls the shared
  listening socket, so with `worker.concurrency` above 1 a new connection wakes all of
  them and one wins `accept()`; the cost was not measured. `catch_workers_output` interleaves
  the lines of overlapping requests.

### Examples

The example above; a failure example: a request that calls `exit()` ends only that request;
a request that triggers a fatal error ends the child's requests
[test: `worker-exit.phpt`, `worker-fatal-error.phpt`, `worker-async-fatal-error.phpt`].

### Design decisions and rejected alternatives

| Alternative | Why not |
|---|---|
| Fork a process per request after boot | Does not reduce memory per waiting request; it is the classic model with a warm start |
| Threads only | Real parallelism for CPU work (piece 5), but a thread per waiting request costs memory and ZTS builds are not the default |
| A new async API in userland | Out of scope; reviewers of earlier proposals objected to the surface, and it would not help existing applications [verified: the working notes' reading of the True Async threads] |
| Per-request kernel boot as the isolation workaround | Works, defeats the point of worker mode; documented as the fallback for applications that are not safe |

### Naming

`php_worker_handle_request()` and `worker.*`. NAMING in the working notes records the
alternatives considered. <Decision pending: ask on internals.>

### INI settings

None in `php.ini`. Pool directives above.

## Backward Incompatible Changes

- Userland: none. The feature is opt-in per pool; `php_worker_handle_request()` is a new
  function name in the global namespace, defined only in the FPM SAPI. **PENDING:** a search
  of public code for an existing function of that name (GitHub code search, Packagist) has
  not been run.
- Behaviour inside a worker pool differs from classic mode on purpose (state is kept
  between requests; with concurrency, state is shared by overlapping requests). Applications
  that define functions, classes or constants at the top of the request script cannot run in
  a worker (the second request would redefine them) and stay in classic mode.
- C API: see pieces 1 to 3; FPM uses them, no further changes for extension authors beyond
  those.

## Proposed PHP Version(s)

The next minor (8.7 at the time of writing). Whether the global-state concern raised in
earlier threads (changing globals while a request is suspended is a compatibility break for a
minor release) applies here is a question for the discussion: the answer given is that it is
opt-in per pool and documented [verified: that objection was raised, in the threads read for
the working notes].

## Unaffected PHP Versions

Released versions and classic FPM pools are unaffected. No `php.ini` setting changes
default.

## RFC Impact

### To the Ecosystem

Frameworks need a worker script and must keep request data out of shared services; their own
reset hooks (for example a kernel `reset()`) are used by the script's loop. Packagist
polyfills: not applicable (a SAPI function).

### To Existing Extensions

`notes/EXTENSION-STATUS.md`: 21 of 68 bundled extensions changed for worker mode (state or
blocking IO), 19 work with a stated limit (ldap, odbc, ffi and others that block in a
library). Third-party extensions that keep request state in globals need the same care as in
any long-running PHP process; xdebug, New Relic, Swoole and pcov were not tested
[unverified; **PENDING**: a test matrix].

### To SAPIs

FPM only. CLI, CGI, Apache, embed, phpdbg, cli-server are inert.

### To Opcache and JIT

Opcache's shared memory can only restart when no process uses it, which a long-running
script does; the worker script ends and restarts when a restart is pending
(`zend_accel_restart_is_pending()`) [test: `worker-opcache-restart.phpt`,
`worker-opcache-restart-siblings.phpt`, `worker-opcache-revalidate.phpt`]. JIT: the worker
tests were run with `opcache.jit` set to tracing and to function on an NTS debug build of the
tip: no new failure (the one failure is the idle accounting defect above). ZTS with JIT and
TSAN with JIT were not run **PENDING**.

### Platforms and build modes

Linux aarch64, NTS and ZTS, built and tested. Integrated tree, debug builds, full
extension set, run 2026-12-13: FPM suite NTS 237 passed / 47 skipped / 0 failed; ZTS 271 / 13
/ 0 (with ext-parallel). Tip c4758cff73, fresh builds, normal user: NTS 227 / 57 skipped / 0
failed, ZTS 245 / 39 / 0 [verified: see the table above]. Worker tests three times in a row:
no flake. macOS and BSD: not built; the
accept-race behaviour of a non-blocking listen socket polled by several children is
untested on kqueue. Windows: not applicable. musl: threads get an 8 MiB stack (piece 5).
CI matrix of php-src (Windows, 32-bit, ASAN, macOS): **PENDING**.

### Performance

- Classic pools (feature unused): the only changes on the classic path are the hook,
  registry and scheduler paths of pieces 1 to 3 and `fastcgi.c`. Measured on the integrated
  series against the merge base, release NTS: Symfony page through nginx and FPM in classic
  mode, five alternating rounds, median 568.2 requests/s (base) against 562.5 (ours), -1.0 %,
  with a 7 % spread between rounds of one build, so the test resolves about 4 %; p99 medians
  247 and 260 ms with overlapping ranges; every response 200. `Zend/bench.php` and the IO
  micro-benchmarks: see `01`. `php-fpm` binary +0.08 % (file), +0.56 % (text). **Not
  measured:** ZTS, the tips after the benchmark build.
- Worker and async worker: tables above and `BENCHMARKS.md`; the first table is **PENDING** a
  re-run with the committed scripts. **Not measured:** a CPU-bound page, tail latency under
  overload, the cost of the accept wake-ups (all children poll one socket), isolation cost
  of switching requests under load.

### Security and threat model

Classic mode isolates requests by process. Worker mode and async worker mode trade part of
that for speed.

- Worker mode: a request can leave state behind for the next one (statics, globals, objects
  held by the script, connections). The engine resets superglobals, ini, output state and
  the state of bundled extensions; application state is the application's job. A fatal error
  ends the child.
- Async mode adds: a request using CPU for a long time stalls the others; `memory_limit` is
  counted for the child; a crash ends all requests in the child; process-wide state
  (`setlocale()`, `putenv()`, `umask()`, `assert_options()`, tick functions, signals) is
  visible to the others while they overlap; a defined function, class or constant is visible
  to all.
- Requests do not see each other's `$_GET`, `$_POST`, `$_COOKIE`, `$_SERVER`, body, output,
  headers, ini changes, error handlers or shutdown functions [test:
  `worker-async-isolation.phpt`].
- Acceptable: one application, one trust domain. Not acceptable: code of different
  customers in one pool (use classic mode with a pool per user).
- Sanitizer and fuzz runs: ASAN and UBSAN over the worker tests and `zend_test` (NTS, tip
  43d299b208): zero reports in the 263 tests that ran. A deterministic FastCGI input test
  (truncation at every byte offset, 120 seeded corruptions, bogus headers, interleaved ids,
  oversized bodies and parameter names, resets) ran against the tip with no crash and no
  signal in the log; that test is not on the branch yet. ThreadSanitizer: `05-fpm-threads.md`.
  The earlier unlocated "fuzzing reports" are not claimed.

### Maintenance burden

`sapi/fpm/` gains about 12,900 added lines against the merge base across pieces 4 to 6, of
which most are tests (87 `worker-*` files in this piece). `fpm_worker.c` is 1,064 lines. FPM
maintainers carry the review.

## Relationship to Io\Poll and the Scheduler ABI RFC

- **Io\Poll** [verified: accepted, in the base]. `Io\Poll\Context::wait()` waits through the
  hook for the epoll and poll backends when a worker handler is installed (piece 1); the
  worker mode itself does not use the Polling API. The question whether the hook should be
  expressed through `php_poll_*` is open question 1 of `01`.
- **Scheduler ABI RFC and php-src PR 22561** [verified: draft v0.9, PR open, 2026-12-12].
  FPM worker mode uses the scheduler of piece 3, which does not use that ABI. Both could
  exist; whether both can be active in one process is not known. If the ABI lands, the
  question of which module is the IO provider of a thread has to be settled with its author (a thread has one).

## Open Questions during discussion (to be empty at the vote)

1. Opcache restart tests: intermittent failures (3 to 7%) were recorded on a loaded machine;
   the 200-run repeats and three full suite runs on the integrated tree did not reproduce
   them. Explain or fix before posting. **PENDING.**
1a. The idle accounting defect for `worker.concurrency` above 1 (claim 5): put the fix and
   its test on the branch before posting.
1b. Whether the `worker-gap-*` tests (failure cases, malformed FastCGI input) go into the
   branch.
2. Pieces 1 to 3 must be discussed first; this RFC depends on them.
3. The earlier FPM early-bootstrap pull request in php-src (#6772, closed) raised persistent
   connections, idle accounting, stale connections and deployment skew [unverified: re-read
   the PR and its discussion before citing; this design restarts the script on reload and on
   opcache restart]. The answer must be written after re-reading it.
4. Windows and macOS: no data.
5. `worker.concurrency` default and limits: bounded to 1024 by the code; the right default
   for a documented recommendation is unmeasured.
6. Process-wide state (`setlocale()`, `putenv()`) with overlapping requests is documented,
   not changed.
7. `php_worker_handle_request()` name collision search not done.

## Future Scope

`worker.threads` (piece 5). A manual page set for php.net (a separate repository). Other
SAPIs using pieces 1 to 3.

## Voting Choices

Primary: "Add FPM worker mode and async worker mode to PHP 8.7 as specified in this RFC?"
Yes/No/Abstain, 2/3 majority. A secondary vote on the naming of `php_worker_handle_request()`
and `worker.*` only if naming is contested before the vote; the wording is fixed before the
vote opens. Not during the end-of-year period; at least two weeks of discussion and an
"intent to vote" mail first [verified: wiki.php.net discussion-and-vote policy, as read for
`RFC-LESSONS.md`].

## Patches and Tests

Branch `topic/fpm-worker` <PR URL>. 87 `sapi/fpm/tests/worker-*.phpt` files in this piece
(124 worker files in the full tree: 21 for threads, 16 for ext-parallel). Standalone CI of
this branch: **PENDING** (CI has never run on the fork). PostgreSQL
tests need a server and are skipped without one; 11 of the NTS worker tests skip in the
reference container (pgsql, mysqli_poll, bz2 compress, DNS).

## References

Discussion and vote archives: <added later>. Working notes: `notes/rfc-material/`
(README, FAQ, MIGRATING, THREAT-MODEL, ISOLATION, BLOCKING-IO, SUSPENSION-POINTS),
`notes/BENCHMARKS.md`, `notes/ECOSYSTEM-COMPATIBILITY.md`. These are not part of the RFC;
the RFC text above must stand alone.

## Rejected Features

None yet. Considered while writing and not included: a userland async API; one process per
request after boot; a thread per request instead of fibers.

## Changelog

* 2026-12-13 0.1: Initial draft (not published). Test counts re-verified; one defect
  (idle accounting with concurrency above 1) recorded; sanitizer results added.

---

## Prior discussion and how this differs

- **True Async RFC (canceled).** Status Canceled; a vote on version 1.6 started on
  2025-11-19 and was stopped by the author on 2025-11-23; the 1.7 vote was never held
  [verified: wiki page and externals.io messages, 2026-12-12]. It proposed a userland
  concurrency API. This proposal proposes none. The concerns in those threads that apply
  here: size and reviewability, backward compatibility with shared and global state,
  and an explicit list of where a request can suspend [verified: working notes' reading of the
  threads]. Answers: the proposal is split into pieces 1 to 6; state is handled by piece 2
  and is opt-in per pool; the suspension points are the hook's call sites
  (`notes/rfc-material/SUSPENSION-POINTS.md`).
- **Scheduler ABI RFC and PR 22561** [verified: open, 2026-12-12]: engine-level, no new
  PHP symbols, IO remains blocking. This proposal does not depend on it and does not
  conflict with it in the code; whether both can be active in one process is not known.
- **Polling API** [verified: accepted and in the tree]: used by `Io\Poll\Context::wait()`
  under the hook for two backends (piece 1).
- **FPM's own history.** See open issue 3.

## Unverified, do not use

- Fuzzing claims beyond the one input test named under Security, which is not on the branch.
- That FrankenPHP worker mode serves one request at a time per thread, as a contrast
  [unverified: stated in the working notes' FAQ without a source].
- Any comparison with Swoole, RoadRunner, AMPHP or ReactPHP beyond the ReactPHP numbers in
  `notes/BENCHMARKS.md` (an experiment with a hook-based loop, not a claim about the
  project) [unverified].
- Sanitizer results for ZTS ASAN, JIT with a sanitizer, and TSAN on the final tip (see Security).
- Compatibility with xdebug, New Relic, pcov, and with JIT on ZTS.
