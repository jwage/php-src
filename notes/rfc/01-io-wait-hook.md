# Piece 1: IO wait hook and helper-thread pool

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

DRAFT. Not posted, not sent. Written 2026-12-13 from the topic branches `topic/io-hook`,
`topic/io-streams`, `topic/io-standard`, `topic/io-extensions`, `topic/io-pgsql`.

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
that passed in the run named; **pending** = not done or not known. In the body the same
tags appear inline as [verified: where], [code], [test: name], PENDING. Claims about
another project that are not verified are not in the body; they are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-13. Base `a994c624f0` (php-src master when the work began; later master commits are not merged in).
Pushed tips used for this piece (public fork, remote-tracking state of the notes checkout):
`topic/io-hook` 32f54f99d4, `topic/io-streams` b79f2ed6bd, `topic/io-standard` e1893f7199,
`topic/io-extensions` debfb1cac4, `topic/io-pgsql` c301627eff. The integration branch
`fpm-async` c4758cff73 contains all of them.
Not in the pushed tips (local commits, not pushed): `bd23809ffe` (zend_test builds on
Windows without the POSIX-only hook), `62162031a3` (C11 atomics instead of GCC builtins for the
lazy fiber page size, which the pushed patch writes with `__atomic_*`), `5815703a30` (macOS
environment access in `proc_open`). Statements about Windows and macOS rest on reading, not
on a build.

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | The series adds C API only; the only new PHP functions are `zend_test_*` helpers in `ext/zend_test` | code | `git diff` of the five branches touches `main/`, extension call sites, `ext/zend_test`, build files |
| 2 | Each branch builds alone (debug, NTS) and its suites pass with no failure beyond the four that also fail on the base | verified | per-branch runs of 2026-12-13, see table in "Tests" |
| 3 | With no handler installed the unused path is not distinguishable from noise, except numeric `gethostbyname()` which was +5.9 % and is +0.1 % after the fix | verified | `BENCHMARKS.md`, release NTS, one machine; ZTS and the tips after the benchmark build not measured |
| 4 | A second owner cannot take the hook | test | `ext/zend_test/tests/io_wait_claim.phpt` |
| 5 | Pipe writes, `exec`, `mail()`, `sleep()` through the hook hold no helper thread / are not shortened by an early return | test | the tests named under "Tests" (Linux) |
| 6 | `php_offload_run()`, curl and ftp through the hook are covered by a test in this series | pending | no test in this series; covered only by the FPM series (gap) |
| 7 | Builds on macOS, BSD, Windows | pending | not built; stubs and guards written by reading |
| 8 | kqueue, event-port and WSAPoll backends of `Io\Poll` under the hook | pending | not exercised |
| 9 | php-src CI matrix is green for the series | pending | CI has never run on the fork |
| 10 | Third-party extensions (xdebug, New Relic, pcov, Swoole) | pending | not tested |
| 11 | JIT: no interaction | pending | worker tests under JIT passed on the integration tip (see `04`); nothing JIT-specific for this series |
| 12 | The release-process policy of 2025 lets a feature go in as a PR unless a core developer objects | verified | wiki page read 2026-12-12; whether it is applied in practice: pending |
| 13 | Polling API accepted and in the base; Scheduler ABI RFC draft, PR 22561 open | verified | wiki and PR pages read 2026-12-12; re-check before posting |

## Which kind of proposal this is

A pull request plus a short post on internals, not an RFC. Reasons:

- It adds C API only. No PHP function, class, constant, syntax or INI entry [code:
  `git diff` touches `main/`, `ext/*` call sites and `ext/zend_test` only].
- The release-process policy of 2025 lets a feature go in as a pull request unless a core
  developer objects, and language-visible changes always need an RFC
  [verified: wiki.php.net/rfc/policy-release-process-update, read 2026-12-12; whether the
  policy is applied in practice is not verified]. The feature-proposals policy itself
  [verified: php/policies feature-proposals.rst, fetched 2026-12-13] defines the RFC
  steps (cooldown, intent to vote, vote window) but says nothing about when a pull request
  suffices. Nothing here is language-visible.
- Because it touches about 30 files in extensions with different maintainers, expect a
  request for an RFC anyway. Part C maps this text onto the RFC template so that the
  conversion is mechanical. Decide with the user whether to write the RFC first
  (see "Questions" in `00-submission-plan.md`).

---

## Part A: pull request description

**Title:** Add an IO wait hook (`php_io_wait_handler`) and a helper-thread pool for calls that cannot be polled

### What this does

A SAPI or an embedding application can install one function with the semantics of
`poll()`. Code that waits for a file descriptor, a sleep, a name lookup or a child
process then calls it, so the embedder can run something else (another request, an
event loop callback) while the wait lasts. Calls that cannot be polled (name lookups,
`pclose()`, writes to some descriptors) can run on a small pool of helper threads
while the caller is suspended.

With no handler installed every call site does what it did before. Nothing is
installed by this series; the in-tree consumers are the `zend_test` helper functions
and the tests listed below. The consumer that motivates it is a later series
(request-state registry, scheduler, FPM worker mode), which is not part of this PR.

### The contract (also in `UPGRADING.INTERNALS` and the header comments)

```c
typedef int (*php_io_wait_func)(struct pollfd *fds, unsigned int nfds, int timeout_ms);
extern PHPAPI php_io_wait_func php_io_wait_handler;      /* NULL by default; not on Windows */

PHPAPI bool php_io_wait_claim(const char *owner, php_io_wait_func handler,
                              php_io_wait_can_yield_func can_yield);
PHPAPI void php_io_wait_release(php_io_wait_func handler);
PHPAPI const char *php_io_wait_owner(void);
PHPAPI bool php_io_wait_set_handler(php_io_wait_func handler);   /* unnamed; never replaces a claim */

PHPAPI int  php_io_wait(php_socket_t fd, int events, int timeout_ms);
PHPAPI bool php_io_wait_can_yield(void);                          /* per thread */

PHPAPI void php_offload_run(php_offload_fn fn, void *arg);
PHPAPI void php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon);
PHPAPI int  php_flock_yielding(int fd, int operation);
PHPAPI pid_t php_waitpid_yielding(pid_t pid, int *status, int options);
```

- The handler returns what `poll()` returns; `nfds == 0` is a sleep; it may return `0`
  early, callers loop to their own deadline.
- One handler per process. `php_io_wait_claim()` fails and changes nothing when another
  handler is installed, so two runtimes cannot both suspend the same request
  [test: `ext/zend_test/tests/io_wait_claim.phpt`].
- Under ZTS the handler is called from every PHP thread and gets no context argument.
  It must act as `poll()` in a thread it has no state for. `php_io_wait_can_yield()`
  answers per thread through the `can_yield` function given to the claim.
- `php_offload_run()` functions must use plain C only (no Zend allocator, no PHP
  errors, no engine globals). `php_offload_run_copy()` works on a copy so that tearing
  a request down never waits for the thread.

### What changes in the tree

| Series part | Files [code] | What changes |
|---|---|---|
| hook and pool (`topic/io-hook`) | `main/network.c`, `main/php_network.h`, `main/offload.c`, `main/php_offload.h`, `ext/zend_test/*`, `configure.ac`, `win32/build/config.w32` | the API above; 14 files, +1,039/-6 (about 600 of the added lines are `offload.c` and the two headers) |
| streams (`topic/io-streams`) | `main/network.c`, `main/streams/{plain_wrapper,xp_socket,streams}.c`, `ext/openssl/xp_ssl.c`, `ext/bz2/bz2.c` | stream reads, writes, connects and lookups wait through the hook |
| ext/standard, sockets, session, mysqlnd, poll API (`topic/io-standard`) | `ext/standard/{dns,exec,mail,proc_open,streamsfuncs,fsock,basic_functions}.c`, `ext/sockets/*`, `ext/session/mod_files.c`, `ext/mysqlnd/mysqlnd_connection.c`, `main/poll/*` | the blocking calls of those modules |
| curl, ftp, pdo (`topic/io-extensions`) | `ext/curl/*`, `ext/ftp/ftp.c`, `ext/pdo/pdo_dbh.c` | 5 files, about +150/-5 |
| pgsql, pdo_pgsql (`topic/io-pgsql`) | `ext/pgsql/*`, `ext/pdo_pgsql/*` | libpq calls wait through the hook (14 files, about +2,440/-220, of which about 1,170 are tests that need the FPM worker series) |

The series is meant to be reviewed per call site, not as one diff: each hooked call is
the same one-line change (`poll()` becomes `php_io_wait()`), or a documented
non-blocking rewrite with a fallback. The per-site list is generated by the check in
`notes/tools/check-blocking-io.php` (kept outside the PR).

### What does not change

- No change in behaviour without a handler, except the items under "Independent of a
  handler" in `UPGRADING.INTERNALS`: the IPv6 probe result in `network.c` becomes an
  atomic; a pgsql request that was cut off in the middle of a command closes its
  connection without reading the rest (a bug fix in the default path); a failed host
  lookup run on a helper thread reports its `h_errno`; `preadv2(RWF_NOWAIT)` failure is
  remembered per stream. Each of these is separately listed in `NEWS` or
  `UPGRADING.INTERNALS`. **PENDING:** the claim "no change without a handler" for the
  rest has no automated check beyond the full test suite; see the benchmark below.
- No scheduler, no request-state isolation, no userland API, no preemption. A library
  that blocks in its own code still blocks the process.

### Tests [test]

| Test | Branch | Covers |
|---|---|---|
| `ext/zend_test/tests/io_wait_claim.phpt` | io-hook | claim, release, owner, the unnamed install, refusal of a second owner |
| `ext/standard/tests/streams/pipe_write_holds_no_helper_thread.phpt` | io-streams | a write to a pipe waits for POLLOUT and holds no helper thread (Linux, needs `/proc`) |
| `ext/sockets/tests/socket_connect_lookup_error_code.phpt` | io-streams | `h_errno` of a failed lookup run on a helper thread |
| `ext/standard/tests/general_functions/exec_and_mail_io_wait_handler.phpt` | io-standard | `exec` family, `popen`, `mail()` results, exit codes and no helper thread held (Linux) |
| `ext/standard/tests/general_functions/sleep_io_wait_handler_returns_early.phpt` | io-standard | a handler that returns early does not shorten `sleep()` and friends |
| `sapi/fpm/tests/worker-io-pg-*.phpt` (9 files) | io-pgsql | libpq calls, COPY, large objects, timeouts, aborts; need a PostgreSQL server and the FPM worker series, so they do not run in this PR alone |

No test in this series covers `php_offload_run()` directly, curl, ftp or the pdo
persistent-connection rule. Their tests are in the FPM worker series
(`worker-async-offload.phpt`, `worker-io-helper-pool.phpt`, ...), which depends on this
one. **Gap to close before posting:** a `zend_test`-based test for `php_offload_run()`
and one for `curl_multi_select()` with the early-returning handler.

Results of the branches alone (debug builds, NTS, each branch in its own tree, 2026-12-13,
at the tips of the morning report: io-hook 32f54f99d4, io-streams 4666e586e6, io-standard
e1893f7199, io-extensions debfb1cac4, io-pgsql c301627eff; `io-streams` has one later commit,
the atomic read of the `preadv2` flag, which was not re-run alone):

| branch | suites | run | pass | fail |
|---|---|---:|---:|---:|
| io-hook | `Zend/tests`, `ext/standard/tests/general_functions`, `ext/zend_test` | 6,211 | 6,208 | 2 (known) |
| io-streams | standard, sockets, openssl, bz2, zend_test | 4,245 | 4,244 | 1 (known) |
| io-standard | standard, sockets, session, mysqli, mysqlnd, zend_test | 4,698 | 4,692 | 3 (known) |
| io-extensions | curl, pdo, ftp, zend_test | 430 | 429 | 1 (known) |
| io-pgsql | pgsql, pdo_pgsql, zend_test | 502 | 500 | 1 (known) |

The failures in these runs are the four that also fail on the base build
(`Zend/tests/stack_limit/gh16041_002` without phpdbg, `ext/zend_test` `system_id_reinitialization`,
`ext/mysqli` `mysqli_change_user_set_names` and `mysqli_fetch_field_types`); no new failure. The `worker-io-pg-*` tests did not run on `io-pgsql` alone
(they need the FPM worker branch). On the integration tip c4758cff73 (fresh debug builds, NTS
and ZTS) `Zend/tests/fibers` passed 122 of 122, `ext/standard/tests/file` 607 and 606 with
0 failures, `ext/zend_test` 177 with one failure (the known one).

CI of the series on the php-src matrix: **PENDING.** CI has never run on the fork, so no
result exists for Windows, macOS, 32-bit, ASAN or ZTS jobs.

### Platforms

Built and tested on Linux aarch64, NTS and ZTS, in a container. Not built on macOS,
BSD or Windows [code: see `UPGRADING.INTERNALS`]. The hook and pool are `#ifndef
PHP_WIN32`; `offload.c` has Windows stubs that call the function inline. The kqueue and
event-port poll backends were compiled against stand-in headers only. A read-only portability
review found that `ext/zend_test/test.c` used `poll.h` and `nanosleep()` unguarded (fixed in
the unpushed commit `bd23809ffe`) and that `proc_open.c` used a bare `environ` on macOS (fixed
in the unpushed commit `5815703a30`); neither fix was built on those platforms. The
`preadv2` flag read in `plain_wrapper.c` uses GCC `__atomic_*` builtins; whether that file
compiles with MSVC is not checked. Say this in the PR; do not claim support.

### Performance

- Unused path (no handler installed), measured on the whole integrated series against the
  merge base, release NTS `-O2`, alternating runs, paired ratio ours / base with 95 %
  interval (`BENCHMARKS.md`, scripts and raw data in `bench/`): `Zend/bench.php` -0.6 %
  (-2.1 to +0.9) and +0.5 % (-0.9 to +1.9); `Zend/micro_bench.php` -2.0 % (-4.8 to +0.9)
  and +1.2 % (-3.5 to +6.0); `file_get_contents`, `fread`, `fwrite`, `flock`, `usleep(0)`
  between -1.3 % and +0.2 % with every interval containing 0; Symfony page through nginx
  and FPM in classic mode -1.0 % on the median with a 7 % spread between rounds (the test
  resolves about 4 %); CLI start-up +0.8 % on the median within a 3 % spread. One
  measurable cost was found: `gethostbyname()` of a numeric address, +5.9 % (+4.4 to
  +7.5), 27 ns per call, because the lookup went through a copy and a helper-pool call
  with no handler installed. It resolves in place now (+0.1 %, -0.6 to +0.9, 24 pairs).
  Binary size: `php` +0.29 %, `php-fpm` +0.08 % (file), text +0.42 % and +0.56 %.
  Limits: one 14-core container, a noisy timer (two speed modes seen), one compiler, one
  extension set. **Not measured:** ZTS unused path; the tips after the benchmark build
  (the TSAN annotation, the atomic page size, the atomic `preadv2` flag); the numbers are
  not split per piece.
- Used path: not the subject of this PR. Preliminary numbers for the consumer series are
  in `03-worker-scheduler.md` and `04-fpm-worker-mode.md`.

---

## Part B: post for internals (short)

**Subject:** [PR] IO wait hook for SAPIs and embedders (C API only)

> Hi all,
>
> I opened <PR URL>. It adds one process-wide function pointer with `poll()` semantics
> that SAPIs can install, so code that waits for IO can give way to other work, and a
> small helper-thread pool for calls that cannot be polled. If no handler is installed,
> nothing changes. It adds no PHP function, class, INI entry or syntax.
>
> Why: a SAPI that serves several requests in one process (FrankenPHP-style
> embedders, or the FPM worker work I will post afterwards) needs the engine's waits to
> be interceptable. Today they call `poll()`, `sleep()` or libraries that block.
>
> How it relates to existing work: <see "Prior discussion and how this differs" below,
> pasted as two short paragraphs>.
>
> What I would like: (1) whether this should be an RFC rather than a PR, (2) whether the
> hook should be expressed through the `php_poll_*` context API instead of
> `struct pollfd` (open question, see the PR), (3) owners of the touched extensions to
> look at their call sites.
>
> Not done yet: macOS, BSD and Windows builds; unused-path benchmark (numbers to
> follow).

---

## Part C: RFC template mapping (use only if an RFC is requested)

| Template section | Where the text is |
|---|---|
| Introduction / Motivation | "What this does" and the motivation below |
| Non-goals | "What does not change" |
| Proposal | "The contract" and `UPGRADING.INTERNALS` |
| Backward Incompatible Changes | none for userland; for C API: new symbols only. List the "Independent of a handler" items |
| Proposed PHP Version | next minor (8.7 at the time of writing); no claim for 8.6 |
| RFC Impact | extensions table above; SAPIs: inert unless a SAPI installs a handler |
| Open Issues | below |
| Future Scope | below |
| Voting | one primary Yes/No, 2/3 |
| Patches and Tests | the tests table |

### Motivation, concretely

A request that spends its time waiting for a database holds a whole process for the
duration. One measured workload (a Symfony page that waits 22 ms on PostgreSQL), classic
FPM: 529 requests/s with 14 processes and 1,119 with 48 (**PENDING**: re-run, see
`04-fpm-worker-mode.md`). A runtime that can run other requests while one waits reaches
about 5,400 requests/s with 4 processes on the same machine. This is one workload on one
machine and is not a general claim.

### Open issues carried into the PR

1. `struct pollfd` handler or `php_poll_*` context API? Not decided.
2. Signals: the scheduler's own wait ignores `EINTR`; whether a pcntl signal handler runs
   on time while a request is parked is untested.
3. kqueue, event-port and WSAPoll backends of `Io\Poll`: only epoll and poll backends are
   exercised under the hook.
4. Windows, macOS, BSD: not built.
5. Naming: the names are as in the branches; a review of them was done internally
   (`notes/NAMING.md`). The first post is the last cheap chance to rename.

### Future scope

Per-extension follow-ups (ldap, snmp, odbc and other libraries that do their own IO are
listed as blocking in the notes); moving to `php_poll` if reviewers prefer it.

---

## Part D: the RFC form of this piece (use if an RFC is requested)

Sections of the RFC template that Parts A to C do not carry in full. The text stands alone:
it does not refer to files outside the pull request.

### Relationship to Io\Poll and the Scheduler ABI RFC

- **Io\Poll (Polling API).** Accepted, implemented in the base [verified: wiki.php.net/rfc/poll_api
  and `main/poll/`, read 2026-12-12]. This proposal does not replace it and does not build
  on it: the hook has the shape of `poll()` (an array of `struct pollfd`, a timeout in
  milliseconds), because the code that is hooked (libpq, libcurl, `getaddrinfo`, streams,
  `sleep()`) already holds such arrays. `Io\Poll\Context::wait()` with a non-zero timeout
  does wait through the hook for the epoll and poll backends (4 files, 54 lines added
  [code, counted on an earlier tip, re-count pending]); the kqueue, event-port and WSAPoll
  backends still block and are untested under the hook. Whether the hook should be expressed
  through the `php_poll_*` context API instead is the first open question; both forms are
  implementable on the other (a `php_poll_*` context can serve a `poll()`-shaped handler and
  the reverse), so the question is about which signature extension authors should see.
- **Scheduler ABI RFC and php-src PR 22561.** Engine notification points so one extension can
  register a scheduler; no PHP symbols; IO stays blocking [verified: RFC draft v0.9 and the
  PR, open, read 2026-12-12]. The hook is complementary: it states what happens at an IO
  wait, the ABI states what a scheduler is told about coroutines. If both land, one module
  must own the hook (`php_io_wait_claim()` refuses a second owner). Nothing has been tried
  with both active in one process.

### Impact

- **To existing extensions.** Call sites in `ext/standard`, `ext/sockets`, `ext/session`,
  `ext/mysqlnd`, `ext/openssl`, `ext/bz2`, `ext/curl`, `ext/ftp`, `ext/pdo`, `ext/pgsql`,
  `ext/pdo_pgsql` change as listed in the table above; each one is the same one-line change
  or a documented non-blocking rewrite. Maintainers of those extensions should look at their
  site. Extensions that do their own blocking IO (ldap, odbc, snmp, ffi) are not changed and
  stay blocking under a handler. Third-party extensions need no change; ones that call
  `poll()` themselves are simply not hooked. Compatibility with xdebug, New Relic, pcov and
  Swoole: **pending** (untested).
- **To SAPIs.** Inert unless a SAPI installs a handler. No in-tree SAPI installs one in this
  series; FPM does in piece 4. CLI, CGI, embed, phpdbg, cli-server and Apache run the
  unhooked paths [code].
- **To Opcache and JIT.** None known: the hook is in `main/` and in extension IO calls; it
  does not touch compiled code. Run under JIT: the FPM worker tests passed with
  `opcache.jit` tracing and function on NTS (integration tip, `04`); this series alone was
  not run under JIT **pending**.
- **ZTS.** The handler is one process-wide pointer, installed before threads start, and is
  called from every PHP thread; `php_io_wait_can_yield()` answers per thread. Two atomics
  were needed in this series (the IPv6 probe result in `network.c`, the `preadv2` flag in
  `plain_wrapper.c`); ThreadSanitizer on the thread tests of the integration tip shows no
  report in code of this series after them (`05`).
- **Windows, macOS, BSD.** The hook and pool are POSIX-only by design (`#ifndef PHP_WIN32`);
  on Windows the call sites compile to the calls they replaced. macOS and BSD: not built.

### Backward Incompatible Changes

- Userland: none intended. Four behaviours change without a handler, each a fix in the
  default path and each listed in `UPGRADING.INTERNALS`: the IPv6 probe result becomes an
  atomic; a pgsql request cut off in the middle of a command closes its connection instead
  of reading the rest; a failed lookup run on a helper thread reports its `h_errno`; a
  failed `preadv2(RWF_NOWAIT)` is remembered per stream (and for the process when the kernel
  lacks the call). Research into how many users depend on any of them: **pending**.
- C API: new symbols only. No existing signature changes.

### Cost when unused

See "Performance" above: no measurable cost except the one fixed `gethostbyname()` path;
ZTS and later tips not measured.

### Open Questions during discussion (to be empty at the vote)

1. `struct pollfd` signature or `php_poll_*` context API?
2. How does this relate to IO hooks already implemented by others, if they exist?
3. Which owner (hook, scheduler ABI) wins if both are loaded?
4. Timely signal handling while a request is parked (php-src PR 22538 territory, untested).
5. kqueue, event ports, WSAPoll under the hook: untested.
6. Windows, macOS, BSD builds; the php-src CI matrix.
7. Names (`php_io_wait_*`, `php_offload_*`): `NAMING.md`; the first post is the last cheap chance.
8. Tests for `php_offload_run()`, curl and ftp inside this series.
9. API surface: the hook has five public entry points (handler, owner name, can-yield query,
   claim, release). Kept as is for now (decided 2026-12-13). Revisit: one struct-based
   registration call instead of several functions, if reviewers find five too many.
10. Helper thread pool lifetime: the threads of `php_offload_run()` are detached and idle in a
    condition wait; they are never stopped or joined. Left as is (decided 2026-12-13); harmless
    at process exit. Revisit: stop and join at module shutdown, which needs a process-wide
    design because the pool is shared by all PHP threads.

### Rejected Features

None yet. Considered and not included, for the record: a per-handle context argument for the
handler (the engine has no per-request pointer to give it under ZTS); preemption; a userland
API.

### Future Scope

Hooking the remaining blocking libraries (ldap, odbc, snmp and others listed as blocking);
moving to `php_poll_*` if reviewers prefer it; a second SAPI consumer.

### Changelog

* 2026-12-13 0.1: Initial draft (not published).

---

## Prior discussion and how this differs

- **Polling API (`Io\Poll`, `main/poll/`).** The Polling API RFC was accepted and its
  code is in the base of this work [verified: wiki.php.net/rfc/poll_api and `main/poll/`
  in the tree, 2026-12-12]. It is readiness polling with backends and a userland API.
  This proposal does not replace it; it makes `Io\Poll\Context::wait()` wait through the
  hook for the epoll and poll backends. Whether the hook should use the poll context API
  is open question 1.
- **Upstream work on IO hooks.** A thread on internals mentioned IO hooks in progress,
  with a pull request that runs signal handlers before restarting syscalls (php-src
  PR 22538, an open draft when read) named as a prerequisite [verified: externals.io
  thread "Concurrency Support in the PHP Engine" and the PR page, 2026-12-12]. No RFC page
  for IO hooks was found. The shape of that design is unknown to this work; this PR makes
  no claim of compatibility with it and is happy to be reshaped.
- **Scheduler ABI RFC and php-src PR 22561.** Engine notification points so an extension
  can register a scheduler; no new PHP symbols [verified: wiki.php.net/rfc/async_scheduler_abi
  (draft v0.9 when read) and the PR, 2026-12-12]. It leaves IO blocking. The hook is the
  complement: it says what happens at an IO wait. If both land, one module should own the
  hook and the scheduler, see `php_io_wait_claim()`. The ABI PR was read, not built.
- **True Async RFC.** Canceled; its 1.7 vote was never held [verified: wiki status page and
  externals.io message 129690, 2026-12-12]. This PR shares none of its userland surface.
  The concern from that discussion that applies here is global state during suspension;
  that is answered by the request-state series (`02-request-state-registry.md`), not by
  this one.
- **Other runtimes.** Ruby 3.0 added a per-thread scheduler consulted when a non-blocking
  fiber would block, with hooks for sleep, IO wait and later DNS and select
  [verified: Ruby 3.0 release news and Fiber scheduler docs as read for
  `notes/LANGUAGE-PRECEDENTS.md`, 2026-12]. Runtimes that cannot make a call
  non-blocking send it to a helper pool: libuv, Python asyncio executors, tokio
  `spawn_blocking` and Ruby's `blocking_operation_wait` do [verified: same document]. The shape here (one hook, helper pool for the
  rest, opt-in by the embedder) is the same, adapted to a C API.

## Unverified, do not use

- Any statement about Swoole's, RoadRunner's or AMPHP's internals or compatibility with
  this hook: not measured, not read [unverified].
- That a FrankenPHP port of the hook is reviewable: the prototype is outside this
  repository [unverified for third parties].
- Merge state of the pull request that introduced the Polling API code (PR 19572 was
  reported closed and not merged; the code is in the base anyway) [unverified].
- The content, status and shape of the IO hooks said to exist in other work [unverified].
