# Piece 1: IO operations on a provider, and the additions

DRAFT. Not posted, not sent. Rewritten 2026-12-14 for the IO layer as it exists after the
rebuild on the API of php/php-src pull request 23997 (the earlier design, `php_io_wait()`
with a `poll()`-shaped handler claimed by name, is kept on the `archive/own-hook-*`
branches and is not described here). This piece is a set of branches, not one:
the lifted core (`topic/io-hook`), our additions (`topic/io-additions`) and nine call-site
branches (`BRANCHES.md` has the graph and the pull request numbers on the fork).

Tags: **verified** = confirmed by reading a public source or by a recorded run on the
date given; **code** = true of the code at the named tip; **test** = covered by a named test
(that the test passed is a separate statement, see "Tests"); **pending** = not done or not
known. In the body the same tags appear inline as [verified: where], [code], [test: name],
PENDING. Claims about another project that are not verified are collected under
"Unverified, do not use". See `REVIEW-GUIDE.md`.

## Verified against

Date: 2026-12-14. Base `a994c624f0` (php-src master when the work began). Fork tips read
(they will move; use `git rev-parse`): `topic/io-hook` 29600a11ad, `topic/io-additions`
ea41babd4f, `topic/io-all` 66495cb1b2, `topic/worker-scheduler` 2bb2946324,
`topic/fpm-worker` 9a8e56376e, `fpm-async` c54a83ca3c. Pin of the pull request this piece
continues: `4c3a94e12d4c15cd58dc298048e04abd841c8f90` (draft, read 2026-12-13, not
re-read since; `UPSTREAM-SYNC.md`).

| # | Claim | Tag | Basis |
|---|---|---|---|
| 1 | The core is lifted from the pinned commit with names and signatures unchanged; eleven source files are byte-identical to the pin (`main/php_deadline.h`, `Zend/zend_hrtime.h`, `main/io/php_io_pipe.c`, `main/io/php_io_queue_poll.c`, `main/poll/{poll_core,poll_source,php_poll_internal,poll_backend_epoll,poll_backend_eventport,poll_backend_poll,poll_backend_wsapoll}.c/.h`) | code | `git diff 4c3a94e12d fork/topic/io-hook -- <file>` is empty for each |
| 2 | The differences of `main/php_io_hooks.h`, `main/io/php_io_hooks.c` and `main/php_io.h` from the pin are small: the Ring's header and its one `HAVE_IOR` call are removed, a contract comment is added to the header, `php_io_waitpid()` asks `waitpid(WNOHANG)` once when no process source can be opened | code | same diff (46 lines added, 11 removed over `php_io_hooks.c`, `php_io_hooks.h`, `php_io.h`, `php_poll.h`; part of the `php_poll.h` lines is a difference of the merge base, not our change) |
| 3 | With no provider installed every converted call site behaves as before; the core makes no descriptor non-blocking | code | contract comment at the top of `main/php_io_hooks.h`; each call-site branch has a `*_no_provider` test (named below) |
| 4 | A wait cut short fails with `ECANCELED` and an uncatchable unwind exception pending; no `zend_bailout()` crosses the API | code | `main/php_io_hooks.h` contract, `php_io_run_ex()`; scheduler: `php_scheduler_wait_cancelled()` in `main/php_scheduler.c` |
| 5 | A second provider cannot be installed; `php_io_hooks_owner()` names the holder of one registered through the additions | code | `php_io_hooks_register()` in `main/io/php_io_hooks.c`, `main/io/php_io_hooks_ext.c`; test: `ext/zend_test/tests/io_hooks/install.phpt`, `io_additions/can_yield.phpt` |
| 6 | The whole stack builds and passes on Linux NTS and ZTS and the scheduler tests pass on macOS | verified (earlier run) | numbers in `REVIEW-DEFERRED.md` ("Test results"); not re-run for this document |
| 7 | Per-branch test runs, CI of the php-src matrix | pending | not recorded in these notes; CI has not been run on the fork for this layout |
| 8 | Builds on BSD, event-port backends, Windows | pending | not built (`REVIEW-DEFERRED.md`) |
| 9 | Cost of the unused path on the rebuilt stack | pending | `BENCHMARKS.md` was measured on the earlier layout |
| 10 | Third-party extensions (xdebug, New Relic, pcov, Swoole) | pending | not tested |

## Which kind of proposal this is

Undecided, and not ours alone. The core is the work of another author's draft pull request
(23997); this piece continues it: the same typed operations and provider, call sites written
on that API by us, and a separate layer of additions. Whether it goes as pull requests on
top of that draft, after it, or as an RFC is for the PR author and the maintainers to say
(`00-submission-plan.md`, "What changed on 2026-12-14"). No contact has been made.

What can be said from the code:

- Without a PHP-visible change: the only PHP functions added by the branches are `zend_test_*`
  helpers (`ext/zend_test`). No class, constant, ini entry or syntax is added by the lifted
  core as taken (the userland `Io\Hooks` API and the Ring are not lifted) [code].
- The release-process policy of 2025 lets a feature go in as a pull request unless a core
  developer objects, and language-visible changes need an RFC [verified:
  wiki.php.net/rfc/policy-release-process-update, read 2026-12-12; whether it is applied in
  practice is not verified]. Part C maps this text onto the RFC template in case an RFC is
  requested.

---

## Part A: what it is (pull request description draft)

### The model

A call that would wait describes the wait as a typed operation and calls `php_io_run()`:

```c
php_io_op op;  php_io_op_result result;
php_io_op_poll(&op, handle, fd, PHP_POLL_READ, deadline);
php_io_run(&op, &result);
```

- **Operations** (`php_io_op_type` in `main/php_io_hooks.h`): Poll, Timer, Read, Write, Recv,
  Send, Accept, Connect, GetAddrInfo, GetNameInfo, Fsync, WaitPid, SigWait and Any (several
  Poll and Timer members, first one wins).
- **Provider.** At most one per thread (`FG(io_hooks)`), installed with
  `php_io_hooks_register()`. It is a struct `php_io_hooks { ops, flags }` embedded in the
  provider's own struct; `ops` has `run()` (may suspend the caller), optional `add()`/`remove()`
  for registrations, and `dtor()`. It is cleared at request shutdown. A second registration
  fails; there is no replacement and no chain.
- **Answers.** `run()` fills a `php_io_op_result`: `DONE` (the provider performed it),
  `READY` (the descriptor is ready; the core performs the syscall), `TIMEOUT`, `INTERRUPTED`,
  `CANCELLED`, or `UNSUPPORTED` (the core does it itself). A `DONE` that cannot be right is
  an `Error` ("The IO provider completed an operation with an invalid result").
  Capability flags (`FILES`, `DIRECT_DATA`, `DIRECT_ACCEPT`, `EDGE_REGISTRATIONS`,
  `LEVEL_REGISTRATIONS`) say which operations are submitted without trying the syscall first;
  with none set, a data operation reaches the provider only after the syscall returned `EAGAIN`.
- **Wrappers** for call sites: `php_io_poll()`, `php_io_recv()`, `php_io_send()`,
  `php_io_read()`, `php_io_write()`, `php_io_accept()`, `php_io_connect()`, `php_io_sendto()`,
  `php_io_recvfrom()`, `php_io_fsync()`, `php_io_getaddrinfo()`, `php_io_getnameinfo()`,
  `php_io_sleep()`, `php_io_waitpid()`, `php_io_sigwait()`, and `_ex` forms that take the
  handle of a registrant that is not a stream. They return like the syscall, with errno
  `ETIMEDOUT` or `ECANCELED`. A stream passed to a wrapper is frozen for the call; another
  access throws "Concurrent access to a stream".
- **Deadlines** are absolute (`php_deadline`, `zend_hrtime()` nanoseconds): infinite is `-1`,
  non-blocking is `0`. A provider that answers before the deadline with nothing ready is a
  wakeup, not a timeout; the wrappers' callers wait again.
- **Without a provider** `php_io_run()` does the syscall first, then waits on the core's own
  poll queue for the deadline, then does the syscall again.
- **Cancellation.** A provider that must cut a wait short throws (the scheduler uses
  `zend_throw_unwind_exit()`) and returns `FAILURE`; the wrapper then returns the syscall's
  failure value with `errno == ECANCELED` and `EG(exception)` set. The caller checks right
  after the call, releases what it holds, returns failure, does not retry and raises no
  message of its own. A wait made while an exception is already pending fails the same way
  without reaching the provider. Nothing is built for `zend_bailout()` across `run()`.

### The additions (ours; `topic/io-additions`; no struct or function of the lifted core changes)

Files: `main/php_io_hooks_ext.h`, `main/io/php_io_hooks_ext.c`, `main/php_offload.h`,
`main/offload.c`.

```c
php_io_hooks_ext_register(php_io_hooks *hooks, const php_io_hooks_ext_ops *ext_ops);
php_io_hooks_ext_unregister(void);
bool php_io_can_yield(void);            /* per thread */
const char *php_io_hooks_owner(void);   /* label of the installed provider, else NULL */
php_io_failed_by_exception(int result); /* result < 0 && errno == ECANCELED && EG(exception) */

php_offload_run(fn, arg);               php_offload_run_copy(fn, arg, size, abandon);
php_flock_yielding(fd, op);             php_waitpid_yielding(pid, &status, options);
php_offload_set_max_threads(n);
```

- `php_io_hooks_ext_ops` has the provider's `php_io_hooks_ops` as first member plus a
  `can_yield` callback, an `owner` label and `ext_flags`.
- `php_io_can_yield()` answers whether the code that is about to wait can be parked by the
  installed provider now: true only for a provider registered through the additions, while no
  fiber switch is blocked, and when its callback agrees. A provider installed plainly reads as
  "cannot yield". `php_io_hooks_active()` of the core only says that a provider is installed.
  Call sites that choose a different strategy when they can suspend gate on it (non-blocking
  libpq, a call handed to a helper thread, persistent connections refused).
- The helper pool runs a plain-C function on a helper thread while the caller is parked (a Poll
  on a notification pipe), only where `php_io_can_yield()`; elsewhere the function runs in the
  caller. `php_offload_run()` returns false when the wait was cancelled (exception pending, output
  not to be read); `php_offload_run_copy()` works on a copy and does not wait for the thread when
  cancelled, calling `abandon` exactly once. `php_flock_yielding()` and `php_waitpid_yielding()`
  try without blocking and pause with a Timer operation (1 to 50 ms growing); they hold no
  thread. The pool is process wide, default 4 threads, started on first use; helper threads are
  detached and never stopped [code].
- Persistent connections are not shared where a request can suspend: `pfsockopen()`,
  `stream_socket_client()` with `STREAM_CLIENT_PERSISTENT`, `PDO::ATTR_PERSISTENT` and
  `pg_pconnect()` open a normal connection when `php_io_can_yield()` (`UPGRADING.INTERNALS`;
  test: `ext/zend_test/tests/io_policies/persistent_sockets.phpt`, `ext/pdo_sqlite/tests/pdo_persistent_can_yield.phpt`).
  `PHP_IO_HOOKS_EXT_F_PERSISTENT` is reserved for a provider that outlives the request and is
  refused today.

### What the call-site branches change

| Branch | Converted | Tests (names) |
|---|---|---|
| `io-streams` | stream sockets and TLS waits through `php_pollfd_for_io()` (declared in `main/php_network.h`; a Poll operation through `php_io_poll_ex()` in `main/network.c`); a blocking `send` on a provider path is `MSG_DONTWAIT` plus a wait; pipe and FIFO waits; `php_network_connect_socket()` (Connect), `php_network_accept_incoming_ex()`; OpenSSL handshake and data waits (every wait result checked) | `ext/standard/tests/streams/io_hooks_{socket_waits,socket_cancel,socket_early_wakeup,socket_no_provider,pipe_waits,pipe_no_provider,sendto_full_receiver}.phpt`, `ext/openssl/tests/io_hooks_tls_waits.phpt` |
| `io-files` (on additions) | slow regular-file reads and device writes offloaded to the pool; `flock()` and the session file lock via `php_flock_yielding()`; session files GC offloaded | `ext/session/tests/session_files_io_provider_{lock,gc}.phpt`, `ext/standard/tests/file/flock_yielding.phpt`, `streams/stdio_offload_*.phpt` |
| `io-sockets` | `ext/sockets`: accept, connect, recv/read, recvfrom, send/write, `sendmsg`/`recvmsg`, readiness waits, `getaddrinfo`; `SO_RCVTIMEO`/`SO_SNDTIMEO` become deadlines | `ext/sockets/tests/socket_io_hooks_*.phpt` (8) |
| `io-dns` | `php_network_getaddresses()`, `php_network_gethostbyname()`, `gethostbyaddr()` through GetAddrInfo/GetNameInfo | `ext/standard/tests/network/dns_io_hooks{,_cancel}.phpt`, `ext/sockets/tests/socket_connect_lookup_error_code_io_hooks.phpt` |
| `io-process` | `exec()` family and `proc_close()` wait with `php_io_waitpid()`; `mail()` writes with `php_io_write()` and waits for the child; reaper for orphaned children | `general_functions/exec_io_provider{,_cancel}.phpt`, `mail_io_provider*.phpt` |
| `io-time-select` | `sleep()`, `usleep()`, `time_nanosleep()`, `time_sleep_until()` via `php_io_sleep()`; `stream_select()`, `socket_select()`, `mysqli_poll()` via `php_select_yielding()` (an Any of Poll members and a Timer) | `sleep_io_provider{,_signal}.phpt`, `stream_select_io_provider.phpt`, `socket_select_io_provider.phpt`, `mysqli_poll_io_provider.phpt` |
| `io-ftp` | `ext/ftp` waits via `php_io_poll()` | `ext/ftp/tests/ftp_io_provider.phpt` |
| `io-curl` | the engine of 23997 lifted onto this core: `curl_multi_socket_action()` plus one Any operation under a provider; `curl_exec()` keeps `curl_easy_perform()` without one | `ext/curl/tests/curl_exec_io_provider{,_early,_keepalive}.phpt` |
| `io-pgsql` (on additions) | `pgsql`, `pdo_pgsql`: libpq's non-blocking interface with `php_io_poll()` and `php_io_sleep()`, connect/reset/cancel on a helper thread, selected by `php_io_can_yield()` | `ext/pgsql/tests/io_wait_*.phpt`, `pg_pconnect_can_yield.phpt` |

Further sites on later branches: FastCGI reads and writes use `php_io_poll()` (`main/fastcgi.c`,
`topic/fpm-worker`); `Io\Poll\Context::wait()` waits through the provider when the thread can
yield (commit af7184f3f0 on `topic/fpm-worker`, test `ext/standard/tests/poll/poll_wait_scheduler.phpt`);
`dns_get_record()`, `dns_check_record()` and `getmxrr()` run the resolver on a helper thread
(`ext/standard/dns.c`, `topic/fpm-worker`).

### The scheduler as a provider

`main/php_scheduler.c` (`topic/worker-scheduler`) is the one provider in the tree besides the
test providers of `ext/zend_test`. See `03-worker-scheduler.md`.

### What does not change, and what blocks

- No behaviour change without a provider, as stated in the header contract. The branches also
  carry changes that apply regardless of a provider; each is in `NEWS` or `UPGRADING.INTERNALS`
  of its branch (for example the IPv6 probe result of `network.c` becomes an atomic, an
  optional commit reports the resolver error of a failed `gethostbyname_r()` in `h_errno`).
  PENDING: no automated check of "no change without a provider" beyond the test suites.
- No preemption, no userland API added by the branches. A library that blocks in its own code
  still blocks the thread (`rfc-material/BLOCKING-IO.md`).

### Tests [test]

- Core: `ext/zend_test/tests/io_hooks/{install,timer,poll,getaddrinfo,ops,sockets_and_processes,sigwait,cancel,shutdown,thread,waitpid_gone}.phpt`
  against the C test provider in `ext/zend_test/io_hooks.c` (POSIX only).
- Additions: `ext/zend_test/tests/io_additions/{can_yield,can_yield_request_end,flock_cancel,flock_waitpid_yielding,offload_fork,offload_run,offload_run_cancel,offload_run_cancel_catch,offload_run_copy_abandon,offload_run_copy_uncollected,offload_run_copy_withdrawn}.phpt`
  against `ext/zend_test/io_additions.c`.
- The per-branch tests are in the table above. Results: `REVIEW-DEFERRED.md` ("Test results").
  Per-branch runs on the rebuilt stack and CI results are PENDING.

### Platforms

Built and tested on Linux (NTS and ZTS) and, for the scheduler tests, macOS. Not built on
Windows, FreeBSD or with the event-port backend; the kqueue and event-port poll backends are
untested (`REVIEW-DEFERRED.md`). The pool needs POSIX threads and runs the function inline
elsewhere.

### Performance

Not re-measured on the rebuilt stack. `BENCHMARKS.md` holds the measurements of the earlier
layout, with its own caveats; do not quote them for this piece.

---

## Part B: draft of a short post (not to be sent; the form is undecided)

> This continues the typed-operation IO hooks API of php/php-src#23997. The core is lifted
> from a pinned commit with names and signatures unchanged; our call sites (streams, TLS,
> sockets, DNS, processes, sleep and select, ftp, curl, pgsql) are written on it, and a separate
> layer adds `php_io_can_yield()`, a helper-thread pool and a persistent-connection rule. With
> no provider installed nothing changes at a converted site. A provider that cuts a wait short
> throws and returns failure with `ECANCELED`; the call site unwinds. A scheduler for
> FPM worker mode is the first in-tree provider (a later piece).
>
> Questions: how the work should be shaped relative to the draft (on top of it, or after it),
> whether the additions belong in core, and whether `Io\Poll\Context::wait()` should yield
> under a provider.

---

## Part C: RFC template mapping (only if an RFC is requested)

| Template section | Where the text is |
|---|---|
| Introduction / Motivation | Part A, "The model", and `rfc-material/IO-HOOK.md` |
| Proposal | Part A and `UPGRADING.INTERNALS` of the branches |
| Backward Incompatible Changes | none for userland; C API: new symbols only. List the items that apply without a provider |
| Proposed PHP Version | next minor (8.7 at the time of writing); no claim for 8.6 |
| RFC Impact | the call-site table; SAPIs: inert unless a SAPI installs a provider |
| Open Issues | below |
| Voting | one primary Yes/No, 2/3 |
| Patches and Tests | Part A, "Tests" |

### Relationship to Io\Poll and the Scheduler ABI RFC

- **Io\Poll.** Accepted and in the base [verified: wiki.php.net/rfc/poll_api and `main/poll/`,
  read 2026-12-12]. The lifted core includes a poll queue (`main/io/php_io_queue_poll.c`) built on
  its backends. `Io\Poll\Context::wait()` is the provider's own blocking wait in the pull
  request; on `topic/fpm-worker` it yields when the thread can yield (see open question 4).
- **Scheduler ABI RFC and php-src PR 22561.** Engine notification points so one extension can
  register a scheduler; no PHP symbols; IO stays blocking [verified: RFC draft v0.9 and the PR,
  open, read 2026-12-12; re-check before posting]. Two providers cannot be installed on one
  thread, so a scheduler of that RFC and ours would not both park the same request; nothing
  has been tried with both loaded.

### Impact

- **Extensions.** The call-site table. Extensions that do their own blocking IO (ldap, odbc,
  snmp, ffi) are not changed and stay blocking. Third-party extensions need no change;
  ones that call `poll()` themselves are not waited through the provider.
- **SAPIs.** Inert unless a SAPI installs a provider. The only in-tree provider is the
  scheduler used by FPM async worker mode (piece 4).
- **ZTS.** The provider and the additions' record are per thread; each PHP thread installs its
  own. A thread that has none (for example an extension's own PHP thread) waits as the core does
  and `php_io_can_yield()` is false there. The helper pool is process wide.

### Open Questions during discussion (to be empty at the vote)

1. Shape relative to 23997 (on top, after, folded in): the PR author's call.
2. Do the additions (`php_io_hooks_ext_register()`, `php_io_can_yield()`,
   `php_io_hooks_owner()`, `php_io_failed_by_exception()`, the pool) belong in core?
3. A provider that outlives the request (`PHP_IO_HOOKS_EXT_F_PERSISTENT`, refused today): needed?
4. `Io\Poll\Context::wait()` under a provider: the code on `topic/fpm-worker` yields
   (af7184f3f0); `UPGRADING.INTERNALS` and `REVIEW-DEFERRED.md` (D5) say it does not. To be
   reconciled before anything is posted.
5. Descriptors made non-blocking by the pull request's call sites without a provider: we do
   not take that (`UPSTREAM-SYNC.md`).
6. Windows, FreeBSD, event ports, macOS beyond the scheduler tests; CI.
7. The helper pool's threads are never stopped or joined; a stop needs a process-wide design.
8. mysqli persistent (`p:`) connections are not covered by the persistent-connection rule.

### Rejected Features

None yet. Considered and not taken: the Ring and its external library, the userland `Io\Hooks`
API (not lifted), making descriptors non-blocking without a provider.

### Future Scope

An opt-in for `Io\Poll\Context::wait()`; a provider with `PHP_IO_HOOKS_EXT_F_PERSISTENT`;
hooking more libraries that do their own IO.

### Changelog

* 2026-12-14 0.2: Rewritten for the rebuild on the API of 23997 (not published).
* 2026-12-13 0.1: Draft for the earlier design (not published; superseded).

---

## Prior discussion

- **Pull request 23997 and 22538** (drafts; heads read 2026-12-13): the API this piece is built
  on; `PR23997-COMPARISON.md` maps what is lifted, adapted and added.
- **Scheduler ABI RFC and PR 22561**, **True Async RFC** (canceled; its 1.7 vote was never held
  [verified: wiki status page and externals.io message 129690, 2026-12-12]), **Ruby's Fiber
  Scheduler** and helper-pool precedents (libuv, asyncio executors, tokio `spawn_blocking`):
  see `RELATION-TO-OTHER-WORK.md` and `LANGUAGE-PRECEDENTS.md`.

## Unverified, do not use

- Any statement about Swoole's, RoadRunner's or AMPHP's internals or compatibility with this
  API [unverified].
- That a FrankenPHP port is reviewable: the prototype is outside this repository [unverified for
  third parties].
- The content and status of IO-hook work by others beyond the pinned heads of 23997 and 22538.
