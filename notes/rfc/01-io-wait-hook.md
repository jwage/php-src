# Piece 1: IO wait hook and helper-thread pool

DRAFT. Not posted, not sent. Written 2026-12-13 from the topic branches `topic/io-hook`,
`topic/io-streams`, `topic/io-standard`, `topic/io-extensions`, `topic/io-pgsql`.

Claim tags used in this file: **[verified: where]** was read at the named source on the
date given in `00-submission-plan.md` (re-check right before posting; pages change).
**[code]** is true of the branch tip named above. **[test: name]** is backed by a test
in the branch. **PENDING** marks a number or result that is not final. A claim about
another project that is not tagged **[verified]** is not in the body; such claims are
collected under "Unverified, do not use" at the end.

## Which kind of proposal this is

A pull request plus a short post on internals, not an RFC. Reasons:

- It adds C API only. No PHP function, class, constant, syntax or INI entry [code:
  `git diff` touches `main/`, `ext/*` call sites and `ext/zend_test` only].
- The release-process policy lets a feature go in as a pull request unless a core
  developer objects, and language-visible changes always need an RFC
  [verified: wiki.php.net release-process / RFC policy pages, as summarised in
  `RFC-LESSONS.md` of the working notes]. Nothing here is language-visible.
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
| hook and pool (`topic/io-hook`) | `main/network.c`, `main/php_network.h`, `main/offload.c`, `main/php_offload.h`, `ext/zend_test/*`, `configure.ac`, `win32/build/config.w32` | the API above; 14 files, about +1,040/-6 (about 600 of the added lines are `offload.c` and the two headers) |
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

CI result on a clean branch with only this series: **PENDING** (not run).

### Platforms

Built and tested on Linux aarch64, NTS and ZTS, in a container. Not built on macOS,
BSD or Windows [code: see `UPGRADING.INTERNALS`]. The hook and pool are `#ifndef
PHP_WIN32`; `offload.c` has Windows stubs that call the function inline. The kqueue and
event-port poll backends were compiled against stand-in headers only. Say this in the
PR; do not claim support.

### Performance

- Unused path (no handler installed): **PENDING**. Planned: `Zend/bench.php`,
  `micro_bench.php`, a Symfony page, NTS and ZTS, this series against its merge base,
  alternating runs, on a quiet machine.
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
