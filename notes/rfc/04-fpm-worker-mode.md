# Piece 4: FPM worker mode and async worker mode (RFC)

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/fpm-worker`
(about +7,980/-30 on top of its parents: `sapi/fpm/fpm/fpm_worker.c` 1,064 lines,
`main/fastcgi.c` +262/-22, 78 `worker-*.phpt` files of about 6,300 lines).

Tags: **[verified: where]** read at the named source (re-check before posting);
**[code]** true of the branch tip; **[test: name]** backed by a test in the branch;
**PENDING** not final. Claims about other projects that are not **[verified]** are not in
the body; see "Unverified, do not use".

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
IO wait hook (sockets, streams, `sleep()`, curl, PostgreSQL and the other calls listed in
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

Preliminary measurement (**PENDING: to be re-run on a quiet machine with a reproducible
script before posting; the numbers below are from the working notes and are one workload on
one machine**). One Symfony page that waits 22 ms on PostgreSQL, 14 cores, `wrk -t4 -c128`:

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
  it [test: `worker-async-pm-dynamic.phpt`, `worker-async-pm-ondemand.phpt`].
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
`worker-opcache-restart-siblings.phpt`, `worker-opcache-revalidate.phpt`]. JIT: not tested
**PENDING**.

### Platforms and build modes

Linux aarch64, NTS and ZTS, built and tested. On the integrated tree (before the
documentation changes of 2026-12-13): FPM suite NTS 237 passed / 47 skipped / 0 failed;
ZTS 271 / 13 / 0 [code: working notes, `STATUS.md`]. macOS and BSD: not built; the
accept-race behaviour of a non-blocking listen socket polled by several children is
untested on kqueue. Windows: not applicable. musl: threads get an 8 MiB stack (piece 5).
CI matrix of php-src (Windows, 32-bit, ASAN, macOS): **PENDING**.

### Performance

- Classic pools (feature unused): **PENDING** (`Zend/bench.php`, a Symfony page, alternating
  runs against the merge base, NTS and ZTS). The only changes on the classic path are the
  hook, registry and scheduler paths of pieces 1 to 3 and `fastcgi.c`.
- Worker and async worker: table above, **PENDING** re-run.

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
- Fuzzing and sanitizer runs: the working notes mention ASAN/UBSAN and fuzzing, but the
  reports were not located [unverified]. **Do not claim them** until found and linked; the
  ThreadSanitizer runs of the thread tests are in `05-fpm-threads.md`.

### Maintenance burden

`sapi/fpm/` gains about 12,900 added lines against the merge base across pieces 4 to 6, of
which most are tests (89 `worker-*` files in this piece). `fpm_worker.c` is 1,064 lines. FPM
maintainers carry the review.

## Open Issues

1. Opcache restart tests: intermittent failures (3 to 7%) were recorded on a loaded machine;
   the 200-run repeats on the integrated tree did not reproduce them. Explain or fix before
   posting. **PENDING.**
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

Branch `topic/fpm-worker` <PR URL>. 78 `sapi/fpm/tests/worker-*.phpt` files in this piece
(124 worker files in the full tree including threads and ext-parallel). Standalone CI of this branch: **PENDING**. PostgreSQL
tests need a server and are skipped without one; 11 of the NTS worker tests skip in the
reference container (pgsql, mysqli_poll, bz2 compress, DNS).

## References

Discussion and vote archives: <added later>. Working notes: `notes/rfc-material/`
(README, FAQ, MIGRATING, THREAT-MODEL, ISOLATION, BLOCKING-IO, SUSPENSION-POINTS),
`notes/BENCHMARKS.md`, `notes/ECOSYSTEM-COMPATIBILITY.md`. These are not part of the RFC;
the RFC text above must stand alone.

## Rejected Features

None yet.

## Changelog

0.1 draft.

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

- That FrankenPHP worker mode serves one request at a time per thread, as a contrast
  [unverified: stated in the working notes' FAQ without a source].
- Any comparison with Swoole, RoadRunner, AMPHP or ReactPHP beyond the ReactPHP numbers in
  `notes/BENCHMARKS.md` (an experiment with a hook-based loop, not a claim about the
  project) [unverified].
- Fuzzing and sanitizer reports (see Security).
- Compatibility with xdebug, New Relic, pcov, JIT.
