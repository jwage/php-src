# Review fixes, decisions, known limitations and test results

Updated 2026-12-14, after the IO part was rebuilt on the API of php/php-src pull request
23997 (see `BRANCHES.md`, `UPSTREAM-SYNC.md`). Everything stated here was read from the
branches, the pull request bodies on the fork, or the working records of the rebuild.
Where something was not checked after the rebuild it says so.

## Review fixes

An internal review of the earlier series (2026-12-13, read-only, by reading the code) found
about 100 items, numbered by area: IH (hook), ST (streams), SD (standard library and its
neighbours), PG (pgsql), EX (other extensions), RS (request state), SCH (scheduler), FW
(FPM worker), TP (threads), PC (parallel). Almost all were fixed on the earlier branches.

When the IO layer was rebuilt on the pull request's API, the rule was that a finding fixed
earlier stays fixed: the behaviour was written again on the new API and the earlier tests
were ported to the new test provider, branch by branch. The branches carry the tests; the
carry-over was not re-audited finding by finding, so a finding that matters should be
checked against the branch's tests, not against this paragraph.

Fixes and changes made in the rebuild itself (from the pull request descriptions):

- Cancellation: an aborted wait fails with `ECANCELED` and an uncatchable unwind exception;
  every converted wait checks its result right after the call and unwinds without retrying
  or raising its own warning. The OpenSSL waits check the result of every wait.
- The scheduler is an IO provider (registered per thread through
  `php_io_hooks_ext_register()`): it parks Poll, Read, Recv, Accept, Write, Send, Connect,
  WaitPid, SigWait, Timer and Any, offloads GetAddrInfo and GetNameInfo, and reports other
  operations as unsupported. An aborted request's pending output buffers are dropped, and a
  test checks that its output does not reach the next request. The accept path no longer
  waits inside the scheduler loop.
- `php_io_waitpid()` on an already collected child ends at once.
- Idle accounting: with `worker.concurrency` above 1, `pm = dynamic` and `pm = ondemand`
  trim and reap idle children (`fpm_request_stage_idle()`, `worker-async-pm-idle.phpt`);
  under `worker.threads` the record is published through `fpm_request_thread_busy(0)`
  (`worker-threads-pm-idle.phpt`).
- `worker-threads-accept-race.phpt`: in concurrent mode `accept()` returns on `EAGAIN`, so a
  thread that lost the accept race no longer stalls its in-flight requests for 500 ms.
- Persistent connections are not shared where a request can suspend; PDO `ATTR_PERSISTENT`
  returns false where the provider can yield.
- Gap tests added to the worker branch: a killed child, `fastcgi_finish_request` edge cases,
  FastCGI fuzzing, silent clients, Revolt/Amp (skips unless `REVOLT_AMP_VENDOR` points to a
  composer vendor directory).

## Decisions D1 to D8

The questions were posed in the split plan of 2026-12-13. Outcomes as they stand in the
branches on 2026-12-14.

| | Question | Outcome |
|---|---|---|
| D1 | Umbrella ref and what to do with the old pull requests | `topic/io-all` exists as a merge-only base for the request-state branch. Pull requests 4 and 6 were closed as replaced; 1, 3 and 5 were kept and now show the new content (1 = lifted core, 3 = streams, 5 = pgsql). The old design is kept on the `archive/own-hook-*` branches. |
| D2 | Provider that outlives the request | **Not implemented.** The worker is one engine request, so the provider can be installed from the worker entry and removed at its end, per thread under ZTS. `PHP_IO_HOOKS_EXT_F_PERSISTENT` is reserved and `php_io_hooks_ext_register()` refuses it. Revisit if a SAPI runs many engine requests per thread. |
| D3 | Selector for the non-blocking libpq path | `ext/pgsql` and `ext/pdo_pgsql` select it with `php_io_can_yield()` (the additions layer), not with "a provider is installed". |
| D4 | `php_network_gethostbyname()`: keep `gethostbyname_r` or replace it | `gethostbyname_r` stays in `main/network.c`; the lookup goes through the provider (GetAddrInfo / GetNameInfo) or an offload to a helper thread. A separate commit reports the resolver error in `h_errno` and can be dropped if a strict no-change is preferred. |
| D5 | `Io\Poll\Context::wait()` through the provider | **Documented as not yielding; the code on `topic/fpm-worker` and above yields (commit af7184f3f0, test `poll_wait_scheduler.phpt`).** The two disagree and the intent is not recorded. See the limitations below. |
| D6 | Curl | The pull request's engine (`curl_multi_socket_action` plus one Any operation) is lifted and built on this tree's core (`topic/io-curl`). |
| D7 | Shared helpers across branches | Resolved by grouping into themed branches: `ext/sockets` message calls and IPv6 names are in `io-sockets`; `mail()` and the reaper are in `io-process`; pgsql is one branch on `io-additions`. |
| D8 | `io-select` as one branch or three | One branch, `io-time-select`: the sleep functions, `php_select_yielding()` and its three callers (`stream_select()`, `socket_select()`, `mysqli_poll()`). |

## Known limitations and deferred items

Status words: *Limitation* = known and accepted for now; *Later* = to be done, not in this
round; *Open question* = needs a decision from reviewers.

| Item | Kind | Detail |
|---|---|---|
| `Io\Poll\Context::wait()` does not yield (per this row; contradicted by the code, see D5) | Limitation | A script that runs its own event loop on `Io\Poll` blocks the thread in `wait()` under a scheduler. Same policy as the pull request. An opt-in is possible later. |
| The persistent-connection rule does not cover mysqli `p:` connections | Limitation | pdo and pgsql are covered. Needs a live server to test. |
| Multi-host pgsql failover uses one connect deadline for all hosts | Limitation | libpq has no public call to move to the next host from outside. If the first host never answers, the attempt fails at the end of the whole `connect_timeout` budget without trying the next host. Hosts that refuse or fail are still skipped. |
| Large objects (`pg_lo_*`) are not offloaded | Limitation | They stay on the query path. |
| Curl and ftp over TLS: retry paths are compile-checked only | Limitation | Curl's own ftp use and `ext/ftp` TLS paths were not run. |
| Windows, FreeBSD and event-port backends are unbuilt | Limitation | Also not built, per the earlier review: musl and Linux x86_64. The scheduler compiles to nothing on Windows. kqueue and event-port poll backends are untested. |
| `WaitPid` / `SigWait` parking is tested on Linux only | Limitation | macOS untested. |
| The ext-parallel yield variant is not ported to the new API | Later | The foreign-thread guard and pool-setting fixes are in place; the variant that lets a parallel runtime yield is not. |
| TSAN coverage is partial | Limitation | 124 `worker-*` tests ran under TSAN with the fiber annotations and no longjmp aborts; the remaining reports are opcache/JIT statistics and interned-string races (suppressed). 13 parallel shutdown tests fail under TSAN because of the test configuration's `process_control_timeout` (a harness effect). Not run under TSAN: JIT, load with `worker.threads` above 1. These runs predate the rebuild. |
| Helper threads of the offload pool are detached and never stopped or joined | Open question | They idle in a condition wait. A stop would need a process-wide lifecycle because the pool is shared by all PHP threads. |
| Persistent provider (D2) | Open question | See D2. |
| Hook surface | Open question | The additions add `php_io_hooks_ext_register()`, `php_io_can_yield()`, `php_io_hooks_owner()`, `php_io_failed_by_exception()` and the offload functions on top of the pull request's API. Whether they belong in core is for reviewers. |
| `setlocale()` and `putenv()` under `worker.threads` | Limitation | Documented as memory-unsafe under threads. |
| Shared accept (thundering herd), `pm.max_requests` overshoot, `catch_workers_output` interleaving | Limitation | Documented in the worker pull request. |
| Three earlier flakes (by the earlier open-items list: `worker-slow-body`, `worker-async-access-log`, the opcache-restart test) | Limitation | Not reproduced in 100 to 200 runs each, so no root cause was found. |
| Request state: boot state kept in thread-local statics of about ten extensions (RS-21); registry API size and FPM bookkeeping in `main/` (RS-25) | Later | Carried over from the earlier review; the request-state branch was not changed in the rebuild. |
| `pdo_dblib` has no behavioural test (no server); extensions reviewed only by reading are listed in `EXTENSION-STATUS.md` | Limitation | |
| No default connect timeout under a provider for pgsql | Limitation | Carried over from the earlier review; matches libpq without a hook. Not rechecked after the rebuild. |

## Test results

The Linux build environment recorded in the working notes is a Debian arm64 container; that these specific runs were made there was not re-verified.

| Build | Result |
|---|---|
| Linux NTS, `fpm-worker` tip, with the stack applied | 462 of 494 passed, 32 skipped, 0 failed |
| Linux ZTS, `fpm-async` tip, with `ext/zend_test` | 505 of 538 passed, 33 skipped, 0 failed |
| macOS | the scheduler tests pass; one environmental failure (`socket-uds-numeric-ugid-nonroot`), identical on the base |

The suites for dns, mail, misc, strings and the main areas (fibers, zend_test, streams,
file, network, poll, sockets, session, pgsql, curl, ftp) had 0 failures on earlier tips of
this stack; they were not re-run after the last rebases. Not tested: Windows, FreeBSD,
event-port, and macOS beyond the scheduler tests. CI results of the fork (pull request 12
exists to run them) are not recorded in these notes.
