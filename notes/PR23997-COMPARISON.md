# PR 23997 compared with our IO wait hook

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

In this document `topic/io-hook`, `topic/io-streams`, `topic/io-standard`, `topic/io-extensions` and `topic/io-pgsql` mean the earlier branches, now kept as `archive/own-hook-*` (same commits). Written 2026-12-13 from a read-only reading of php/php-src PR 23997 (head `4c3a94e12d`) and of `topic/io-hook` (`32f54f99d4`) with its four call-site branches. Nothing was built or run. Claims are tagged [read] (read in source) or [unverified]. The PR is a draft that says it is not meant for review and will be split, so this comparison will age quickly. Our call sites would have to be re-checked against the split series.


Read-only study. Nothing was built or run, nothing was posted or contacted.
Tags: **[read]** = read in source at the commit named; **[unverified]** = inferred, not
confirmed in source or by a run.

Sources read:
- PR 23997 head `4c3a94e12d` (shallow clone of `pull/23997/head`, scratch copy at
  `/private/tmp/claude-501/s/732691534330/scratchpad/pr23997/src`), the PR file list
  (264 files, 27,263 additions per `gh pr view`), the 198 commit list and sizes
  (`/private/tmp/claude-501/s/732691534330/scratchpad/pr23997/commit_sizes.txt`), and the RFC text
  `wiki.php.net/rfc/io_hooks` v1.0 (2026-09-29, "Under Discussion"; saved as `io_hooks.txt` next to
  the clone). The companion RFCs (poll_api_additions, io_ring) were not read; the PoC code was.
- Ours: `fork/topic/io-hook` 32f54f99d4, `topic/io-streams` b79f2ed6bd, `topic/io-standard`
  e1893f7199, `topic/io-extensions` debfb1cac4, `topic/io-pgsql` c301627eff (all contain io-hook;
  base a994c624f0); notes `notes/rfc-material/IO-HOOK.md`, `notes/rfc/01-io-wait-hook.md` on
  `fork/notes`; scheduler `main/php_scheduler.c` on `fork/fpm-async` (read only for how it uses
  the hook).

Line numbers: PR files are as of `4c3a94e12d`; ours are `git show <branch>:<path>` line numbers.

PR status: draft, 0 comments, 6 reviews at 2026-10-13 (reviews' content not read) [read, gh API].
Body says "not supposed to be reviewed as it is ... smaller PR's will be introduced". Author
the PR author wrote 173 of the 198 commits; a second author wrote the first 18
(a May-July 2026 prototype: `stream_set_hook()` called "just before a read or write", later
turned into a `php_pollfd_for()` replacement); 7 more are by a third author and 5 are merges of master
(probably carrying base commits, not checked) [read, gh API].

---------------------------------------------------------------------------------------------

## 1. What PR 23997 contains

### 1.1 Commits (198; sizes are additions/deletions/files from `gh api commits/<sha>`)

The PR is a stack of three RFCs on top of PR 22538 (the PR body says 22538 is a prerequisite
"integrated to this PoC"). Totals over the commit list: +78,600 / -22,003 (the per-commit sum
overstates the net diff, because later commits rewrite earlier ones; net is +27,263 over 264
files) [read].

| Group | Commits (first sha) | Size | Content |
|---|---|---|---|
| A. second author's prototype | 44ee92bfaf .. 6f8e015cce (18) | about +1,900 | `stream_set_hook()`, hook inside `php_pollfd_for()`, stream freeze while hooked (no `fclose()`, no concurrent access), `Context::watch weakly`, curl_exec support, `Hooks::sleep()`, pollMulti. Replaced later by the operation model (see group C). |
| B. Poll API additions | 28aa15c81e +645/-138; 5325be069a +284; 79ac5b5236 +532 (tests); 686a00fa12 +348; a863ed2c0e | about +1,900 | `WeakHandle`, `TimerHandle`, `NotifyHandle`, `Event::Priority`, disarmed one-shot registrations. RFC 1 (poll_api_additions). |
| C. IO hooks core | 5243d4049d +1,163/-148 ("IO operation model and the C poll queue"); 632368c2c5 +1,674/-412 ("php_io_run() call sites + userland op API"); dd77055dcb +514 (syscall-first and direct ladders); 6eec6d4220 +350/-175 (socket/accept/connect/plain file sites); 110d658474, bbb42adee8 (DNS ops, Any op for `stream_select()`/`curl_multi_select()`); 964b7cd47c +313/-304 (TLS via BIO) | about +5,000 | `main/php_io_hooks.h`, `main/io/php_io_hooks.c`, `main/io/php_io_queue_poll.c`, `ext/standard/io_hooks.{c,stub.php}`. RFC 2 (io_hooks). |
| D. curl | 491c0733fe +179/-198 (sockets as persistent ops, reconcile); later fixes (6d356e9a22, 9ada50ddae, edc809b355, 7eb59e2150, #8, #9) | about +900 | `curl_exec()` through `curl_multi_socket_action()` plus an Any op when a provider is active (`ext/curl/interface.c:2740-2940`) |
| E. Processes, signals | 1d0db62ffa +1,790/-153 (32 files); 7e9899597a +962/-183 (kqueue sources); later fixes | about +3,500 | `WaitPid`, `SigWait`, `ProcessHandle`, `SignalHandle` as operations and poll handles; `proc_open` pipes; pcntl |
| F. The Ring | 91a8930663 +1,002 ("main/ring over ior"); 68bcf708a1 +350 (`Io\Ring\Engine`); about 15 later "Ring:" commits | about +4,500 | `main/io/php_io_ring.c` (2,626 lines), `main/php_io_ring.h`, `ext/standard/io_ring.*`; depends on an external library **ior** (`--with-ior=DIR`; CI builds a pinned ior commit) |
| G. Windows | d5459718e1 +211/-81 (15 files); 42b5ec9561 +222; IOCP/overlapped file and pipe commits (about 20) | about +2,500 | overlapped files and pipes, `php_io_pipe_windows.c` (206 lines), WSAPoll |
| H. Streams hardening | "Prevent concurrent access to streams", "Refuse to free a stream an op is suspended on", "Keep a stream error operation stack per fiber", XMLReader/XMLWriter/mysqlnd/curl "refuse use while suspended" | about +1,000 | freeze rules |
| I. Tests and CI | about 40 commits | about +6,000 | `ext/standard/tests/streams/hooks/*`, `ext/curl/tests/curl_exec_io_hook*.phpt`, CI actions to build ior |
| J. Merges, review fixes, platform fixes | rest | small | |

The grouping is mine; the commit list with sizes is in `commit_sizes.txt` (198 lines) and the
subject of every commit is in the `gh api` output [read]. Sizes per group are estimates by
summing the commit sizes I could place, not exact [unverified].

Biggest files in the net diff [read, `gh api pulls/23997/files`]: `main/io/php_io_ring.c` +2,626,
`main/io/php_io_hooks.c` +2,268, `ext/standard/io_hooks.c` +1,697, `ext/standard/io_poll.c`
+1,622/-95, `ext/sockets/sockets.c` +1,130/-34, `main/io/php_io_queue_poll.c` +788,
`ext/curl/interface.c` +532, `main/php_io_hooks.h` +528, `main/streams/plain_wrapper.c`
+404/-21, `ext/standard/streamsfuncs.c` +387, `ext/openssl/xp_ssl.c` +250/-320.

### 1.2 The hook API (what a provider and a call site see)

**Model.** One provider per request, installed into `FG(io_hooks)` (basic globals, thus
per request and per thread; `main/io/php_io_hooks.c:466-498`). A call site never calls the provider
directly: it describes the wait as a `php_io_op` and calls `php_io_run(op, &result)`
(`main/php_io_hooks.h:282`; impl `php_io_hooks.c:951`, `php_io_run_ex` at 1040). With a provider,
`hooks->ops->run(hooks, op, result)` is called on the waiting code's own stack and "may
suspend"; "FAILURE means EG(exception) is set" (`php_io_hooks.h:238-246`). With no provider (or
when the provider answers `PHP_IO_UNSUPPORTED`) the core runs the op synchronously itself
(`php_io_run_sync`, `php_io_hooks.c:895`; `php_io_hooks.c:1075-1085`).

**Types** [read, `main/php_io_hooks.h`]:
- `php_io_op_type` (26-41): `POLL, TIMER, READ, WRITE, RECV, SEND, ACCEPT, CONNECT, GETADDRINFO,
  GETNAMEINFO, FSYNC, WAITPID, SIGWAIT, ANY`.
- `php_io_status` (65-72): `DONE, READY, TIMEOUT, INTERRUPTED, CANCELLED, UNSUPPORTED`.
- `php_io_op_result` (74-79): `status`, `index` (Any member), `res` (bytes, fd or revents), `error`.
- `struct _php_io_op` (93-139): `type`, `flags`, `handle` (zend_object, the `Io\Poll\WeakHandle` of
  the descriptor), `fd`, **`php_deadline deadline`** (absolute `zend_hrtime`, `php_deadline.h:21-24`,
  infinite = -1, 0 = non-blocking), a union per op type, `stream` (frozen for the op), `registration`.
- `php_io_hooks_ops` (238-246) = `run`, `add`, `remove`, `dtor`; `php_io_hooks` (249-252) =
  `ops` + `flags`; registration `php_io_hooks_register(php_io_hooks *)` (254), `_current`, `_active`
  (256-257), `_request_shutdown` (258), `_lock/_unlock` (260-261, "no set_hooks() and no fiber switch
  until unlocked": `php_io_hooks.c:217-227` calls `zend_fiber_switch_block()`).
- Capabilities (227-234): `FILES`, `DIRECT_DATA`, `DIRECT_ACCEPT`, `EDGE_REGISTRATIONS`,
  `LEVEL_REGISTRATIONS`.

**Registration and ownership.** `php_io_hooks_register(hooks)` returns FAILURE when a provider is
installed or while `add/remove/dtor` run; `NULL` uninstalls (`php_io_hooks.c:466-498`). There is
**no owner name**, no claim/release pair; the only owner concept is "one provider per request, no
chain" (RFC text) and an error message "IO hooks are owned by an internal provider" when userland
`Io\Hooks\set_hooks()` meets a C provider (`ext/standard/io_hooks.c:1531`). Userland entry:
`Io\Hooks\set_hooks(?Hooks)`, `get_hooks()`, `is_active()` (`io_hooks.stub.php:318-324`); it returns
the previous provider like `set_error_handler()`. Hooks are cleared at request shutdown by
`php_io_hooks_request_shutdown()` called from `ext/standard/basic_functions.c:502`. The RFC says
"a SAPI never installs one" and "hooks are per request" (RFC, "RFC Impact / To SAPIs") but also
"A scheduler written in C installs its provider before any script code runs" (RFC, "One
provider per request"); no in-tree C provider exists in the PR other than the userland adapter
`php_io_hooks_php` (`ext/standard/io_hooks.c:1308-1420`) [read].

**How a call site asks for a wait.**
- Descriptor readiness: `php_io_poll(stream, fd, events, &deadline)` returns revents / 0 on timeout /
  -1 (`php_io_hooks.h:300`; `php_io_poll_ex` at `php_io_hooks.c:1225`). `stream` may be NULL.
- Data ops go through wrappers with "syscall first": `php_io_read/write/recv/send/accept/connect/
  sendto/recvfrom/fsync` (`php_io_hooks.h:301-355`). The syscall is tried on the (internally
  non-blocking) descriptor; only on EAGAIN is a provider op built (RFC "Syscall first"; commits
  ef87bb5c96, f9d60f1458, 181c333690 "Make pipes non-blocking"). `DIRECT_DATA` skips the first try.
- Names: `php_io_getaddrinfo()`, `php_io_getnameinfo()` (357-364); sleep: `php_io_sleep(deadline,
  &interrupted)` (366; used at `basic_functions.c:1147, 1289`); child: `php_io_waitpid()` (369;
  `proc_open.c:260,306`, `plain_wrapper.c:803`); signals `php_io_sigwait()` (373).
- Several things at once: `php_io_op_any(&any, members, n, results)` with Poll and Timer members only
  ("data operations are never members": RFC); used by `stream_select()` (`streamsfuncs.c:943-985`),
  `socket_select()` (`ext/sockets/sockets.c:1480-1520`), curl (`interface.c:2794-2829`).

**Completion vs readiness.** Both. A provider answers: `READY` (the core performs the syscall),
`DONE` (the provider performed it: `res` bytes or fd), `TIMEOUT`, `CANCELLED`, `INTERRUPTED`, or
`UNSUPPORTED` (the core runs it itself) (`php_io_hooks.c:1180-1190`, `1218-1240`). Result checking:
`php_io_result_valid()` (`php_io_hooks.c`, function `php_io_result_valid`, about line 1010; exact line not noted) rejects a DONE bigger than the buffer. A
readiness-only provider ("Io\Poll\OperationQueue" on `Io\Poll\Context`, `php_io_queue_poll.c`) only
ever says READY/UNSUPPORTED; a completion provider ("the Ring") performs ops.

**Edge/level.** Registrations: `php_io_register_stream/handle`, `php_io_unregister` (182-219).
`PHP_IO_TRIGGER_LEVEL` = "waits need readiness current at arm time"; `EDGE` = "waits follow a drain;
recorded readiness may answer them" (`php_io_hooks.h:182-185`). Provider callbacks `add()/remove()`
only with the capability flag. Op flags `F_AFTER_DRAIN`, `F_CHECKED` (45-50). Without them the
op is a one-shot level wait [read]. A readiness wait through a plain poll() is level by nature.

**Timeouts.** Absolute `php_deadline` in the op; the provider/queue enforces and answers `TIMEOUT`;
"Timeouts never involve cancellation" (RFC). A provider that wakes early with nothing is not
specified for an op: for POLL a `READY` with `res == 0` is turned into "all requested events"
(`php_io_hooks.c:1218-1222`), which works only because the caller then retries the syscall
[read, so a spurious wake costs a retry; not otherwise specified].

**Cancellation.** Provider-initiated: userland provider throws from `run()`, which sets
`EG(exception)` and makes `php_io_run` return FAILURE with `ECANCELED` (`php_io_hooks.c:1075-1083`,
`php_io_hooks.c:1042-1050`: with an exception already pending, no op reaches the provider). The
provider must first cancel the op on its queue (`OperationQueue::cancel`); an in-flight stream
stays frozen until the backend is done ("orphans": `php_io_hooks.c:625-730`). Fiber destroy and
bailout during an op have tests (`stream_errors_fiber_destroyed_in_operation.phpt`,
`..._bailout_in_operation.phpt`). `php_io_hooks_request_shutdown()` (521-575) force-ends what is
left [read].

**What the Ring is.** `Io\Ring\Engine` (`ext/standard/io_ring.stub.php`): an `Io\OperationQueue`
that executes ops itself on io_uring, IOCP or the thread pool of the external **ior** library
(`main/php_io_ring.h:26-72`, `main/io/php_io_ring.c`). It is the "completion provider" companion
RFC. It needs `--with-ior`; without it `HAVE_IOR` is unset and the Ring is absent [read].
The core always creates a poll queue (`FG(io_queue)`, `php_io_hooks.c:792-811`).

**Other hooks inside 23997.** `Io\Poll\Context::wait()` and `waitCompletions()` are deliberately
**not** hooked ("they are what a provider blocks in"; RFC "What is not hooked"). Streams and
curl handles are frozen while an op is in flight (RFC "Streams are frozen"); `pcntl_fork()` throws
while an op is in flight. Descriptors are switched to non-blocking inside the stream layer
(commits ef87bb5c96, f9d60f1458, fbae356a2b, d48f279359): the RFC admits "apart from the
descriptor mode noted above" nothing changes without a provider.

---------------------------------------------------------------------------------------------

## 2. Our hook API (`topic/io-hook` 32f54f99d4)

All [read]. `main/php_network.h` (branch `topic/io-hook`), `main/network.c`, `main/php_offload.h`,
`main/offload.c` (443 lines), `ext/zend_test/test.c`.

- **Handler type** `typedef int (*php_io_wait_func)(struct pollfd *fds, unsigned nfds, int timeout_ms)`
  (`php_network.h:574`), global `php_io_wait_handler` (575), NULL by default, POSIX only. Semantics
  of `poll()`: returns ready count, 0 on timeout (early 0 allowed, callers loop), -1 on error,
  `nfds == 0` is a sleep. Runs on the caller's stack and suspends the request.
- **Ownership.** `php_io_wait_claim(owner, handler, can_yield)` (`php_network.h:613`, `network.c:107`)
  installs the handler and its can_yield query, returns false and changes nothing when another
  handler is installed; `php_io_wait_release(handler)` (614, `network.c:126`);
  `php_io_wait_owner()` names the holder (615, `network.c:96`);
  `php_io_wait_set_handler()` (586, `network.c:137`) installs an unnamed handler and never replaces a
  claimed one (E_CORE_WARNING, returns false); NULL always clears. One handler **per process**;
  debug ZTS asserts a second thread installing another handler (`network.c:81-95`).
- **Can-yield query.** `php_io_wait_can_yield()` (643, `network.c:161`) = handler installed AND
  the per-thread query (set by claim or `php_io_wait_set_can_yield_query()`, 596-597) says the
  calling thread has a scheduler. Used by call sites to choose a yielding strategy and by
  `php_offload_run()`.
- **Wait helpers.** `php_io_wait(fd, events, timeout_ms)` (625, `network.c:175`; handler or
  `php_pollfd_for_ms`), `php_pollfd_for_yielding(fd, events, timeval*)` (646).
- **Offload.** `php_offload_run(fn, arg)` and `php_offload_run_copy(fn, arg, size, abandon)`
  (`php_offload.h:31,40`) run a plain-C function on a process-wide helper pool (default 4 threads,
  `php_offload_set_max_threads`, 61; pool in `offload.c:66-180`, started on first use) while the caller
  is suspended through the hook; when `php_io_wait_can_yield()` is false the function runs in the
  caller. `php_flock_yielding()` (46) and `php_waitpid_yielding()` (52) poll with a pause and use no
  thread. Needs pthreads (configure change).
- **The consumer** (not in this series, in `fpm-async`): `php_scheduler_io_wait()` in
  `main/php_scheduler.c:147` switches the request's fiber out, honours
  `zend_fiber_switch_blocked()` (line 159: then it polls), and installs itself with
  `php_io_wait_claim("php_scheduler", ...)` (465).
- **Contract points.** Handler gets no context argument, finds its own per-thread state, must
  behave like poll() in a thread it does not know (ZTS). Windows: not available (`#ifndef
  PHP_WIN32`; the offload file has stubs).

---------------------------------------------------------------------------------------------

## 3. Call-site table

"23997" column: hooked how (file:line at `4c3a94e12d`). "Expressible" = could our handler's needs
be met through 23997's hooks with a C provider that does what `php_scheduler_io_wait()` does.

| Site | Ours (branch) | 23997 | Expressible on 23997? |
|---|---|---|---|
| stream sockets read/write/connect | `xp_socket.c`, `network.c` `php_pollfd_for_yielding`, `sock_sendto_yielding`, accept loop with re-poll (io-streams) | Yes: `php_io_recv/send/sendto/recvfrom` (`xp_socket.c:83,140,244,274`), `php_io_connect` (`network.c:372`), `php_io_accept` (`network.c:813-829`) | Yes. A provider answers READY for the POLL it receives after EAGAIN. Better than ours: syscall-first, deadlines, freeze. |
| plain files, pipes | `plain_wrapper.c`: `php_stdio_io_offloaded` (pipe read/write on helper thread), `php_io_wait` on pipes, `preadv2(RWF_NOWAIT)` (io-streams) | Yes for pipes and files: `php_io_read/write` (`plain_wrapper.c:608,715`); regular files go to the provider only with capability `FILES` (`php_io_hooks.h:227`) | Pipes: yes (readiness). Regular files: no equivalent of our helper-thread read/write; a provider that does not have `FILES` gets nothing for them (blocking read). Only the Ring (ior) performs file ops. |
| TLS (openssl) | `xp_ssl.c`: `php_pollfd_for_yielding` at 5 sites (io-streams) | Yes, bigger: TLS through a stream BIO, `Recv/Send` ops, cancelled-op state fixes (`xp_ssl.c` +250/-320) | Yes. |
| `stream_select()` | `stream_select_yielding` with one `php_io_wait_handler()` over pollfds (io-standard) | Yes, Any op (`streamsfuncs.c:943-985`) | Yes. |
| `socket_*` (ext/sockets) | `sockets.c`, `sendrecvmsg.c`, `sockaddr_conv.c` via `php_io_wait` / offload for lookups (io-standard) | Yes, large: `php_io_poll_ex/recv_ex/send_ex/connect_ex/accept_ex`, Socket `weak_handle`, `socket_select` Any (`sockets.c:684-880,1480-1520`) | Yes for readiness; ours is smaller. |
| mysqlnd / mysqli | `mysqlnd_select()` replaces `select()` with the handler (`mysqlnd_connection.c`, io-standard) | Not hooked directly; mysqlnd's own `select()` stays blocking, but the stream underneath goes through hooks. Only a "refuse close while suspended" guard (`mysqlnd_connection.c:2346`) | Partly: mysqlnd goes through `php_stream` reads, which are hooked, but mysqlnd's connect/`reap_async_query` multi-connection `select()` (`php_select`) is not [unverified: I did not trace every mysqlnd read path]. Needs our `mysqlnd_select` shim kept. |
| session files (flock, GC walk) | `mod_files.c`: `php_flock_yielding`, GC directory walk on helper thread (io-standard) | **No.** No `flock` op on POSIX; session untouched. RFC lists `flock()` without LOCK_NB as "keeps blocking" | No. Needs our `php_flock_yielding` and `php_offload_run_copy` (arbitrary blocking C). |
| Poll API (`Io\Poll\Context::wait`) | epoll/kqueue/poll backends wait through the handler (`poll_backend_*.c`, `php_poll_yield_wait`, io-standard) | **Deliberately not hooked** (it is the provider's own wait; RFC "What is not hooked") | Conflict: with 23997 a script's own event loop (Revolt/ReactPHP on `Io\Poll`) blocks the whole process in `Context::wait()` unless the loop is the provider. With ours it yields to other requests. Different philosophy. |
| pgsql, pdo_pgsql | libpq non-blocking + `php_io_wait(PQsocket(conn), ...)` (`php_pgsql_async.h`, `pgsql.c`, pdo_pgsql) (io-pgsql, about +1,270/-220 outside tests) | **No.** RFC: "extensions that own their own descriptors, pgsql among them, are not covered and keep blocking" (Future Scope lists it) | Expressible only in principle: `php_io_poll(NULL, PQsocket(conn), events, &dl)` is a legal call (stream may be NULL, `php_io_hooks.h:300`) and a C provider gets a POLL op, so the wait can be done; but there is no "can yield?" query and no per-handle freeze for a PGconn (see section 4). |
| curl | `curl_exec` via multi handle + `php_io_wait_handler` over `curl_multi_waitfds` (`php_curl_multi_wait_yielding`), `curl_multi_select` (io-extensions) | Yes, much more complete: `curl_exec()` drives `curl_multi_socket_action` and waits in one Any op of Poll ops + a timer (`interface.c:2609-2870`, gate `2932`), `CurlSocketPollWeakHandle`, freeze, `curl_multi_select()` | Yes. The multi loop is an fd-readiness wait with a timeout from inside a fiber, which is exactly what a POLL/ANY op is. |
| ftp | `php_io_wait` at 5 `php_pollfd_for_ms` sites (`ftp.c`) (io-extensions) | **No** (`ext/ftp/ftp.c` still uses `php_pollfd_for_ms`, lines 313,1390,1413,1518,1820) | Yes if rebased onto `php_io_poll(NULL, fd, ev, &dl)`. |
| PDO persistent connection rule | `pdo_dbh.c`: persistent off when `can_yield` (io-extensions); similarly `streamsfuncs.c` persistent sockets (io-standard) | **No** (only the freeze: a persistent stream used by a second fiber throws "Concurrent access") | Different mechanism: ours silently does not share; theirs errors. A worker-mode scheduler still needs the policy. |
| proc_open / popen / exec | `exec.c`: spawn + `php_waitpid_yielding`; `proc_open.c`, `plain_wrapper.c` `php_stdio_pclose_run` offload | `proc_open` and `proc_close` hooked: `php_io_waitpid()` (`proc_open.c:260,306`), pipes made non-blocking/overlapped; the `exec()` family now goes through `php_stream_popen()`, whose reads are READ ops and whose close waits with WAITPID (`exec.c`, `plain_wrapper.c`; corrected 2026-12-13 after a second read of the pinned head, 4c3a94e12d; an earlier version of this table said the exec family stays blocking, which was wrong) | Yes for `proc_open` and the exec family (WaitPid op: a provider can answer with pidfd readiness). Not covered: reaping an abandoned child when a request is torn down while the worker lives on (`php_waitpid_orphan`). |
| flock (userland `flock()`) | `plain_wrapper.c` `php_flock_yielding` (io-streams) | No on POSIX (`flock_compat.c` change is Windows LockFileEx only, `ext/standard/flock_compat.c +42/-12`) | No. |
| DNS | `main/network.c`: `getaddrinfo` and `gethostbyname_r` run on helper thread via `php_offload_run_copy`, numeric addresses in place (io-streams) | Yes: `php_io_getaddrinfo()` (`network.c:189`), `gethostbyname/gethostbyaddr` family in `dns.c:186,273,313` via `GetAddrInfo/GetNameInfo` ops | With a readiness-only provider these come back UNSUPPORTED and run synchronously (RFC table: "unsupported, or answered from a userland resolver"). To make them yield a C provider must run `getaddrinfo` itself, on a thread: that is our offload, there is no hook for it. `gethostbyname_r` path (`php_network_gethostbyname`) is not in the PR diff [unverified]. |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | `php_io_sleep_ns` with handler `nfds == 0` | Yes: `php_io_sleep()` Timer op (`basic_functions.c:1147,1289`) | Yes. |
| `mail()` | `mail.c` +182 (io-standard) | `mail.c` +63 only to mask signals (`php_io_poll_signal_child_mask`, `mail.c:458`); popen stays blocking | No. |
| `stream_copy_to_stream`, mmap, sendfile fast paths | disabled when can_yield (`streams.c`) | `php_io_copy` is "out of the fd fast path under a provider" (commit f496664c35) | Same idea. |
| FastCGI read/write in the FPM child | `php_io_wait` in `sapi/fpm` (fpm-async series, not io-*) | **No SAPI work at all** (`sapi/` untouched except CI) | Possible: a C provider/scheduler can call `php_io_poll(NULL, fd, ...)` for the FCGI socket, outside any PHP stream. But hooks are per request and cleared at request shutdown (RFC: "a SAPI never installs one"), and FCGI reads happen before/between requests, where there is no provider by design. |
| fork/pcntl, signals | not handled (poll restarts) | `php_io_signal_pending`, SignalHandle, `pcntl_fork()` throws in flight, forked child gets a fresh queue | n/a |

---------------------------------------------------------------------------------------------

## 4. Gaps in each direction

### 4.1 What our handler needs that 23997 does not expose

1. **A can-yield query that is per thread (ZTS) and per call.** 23997 offers
   `php_io_hooks_active()` (`php_io_hooks.h:257`), which is "a provider is installed in this request",
   not "this call can suspend now". Our sites use `php_io_wait_can_yield()` to choose strategies up
   front: pgsql chooses libpq's non-blocking interface, `php_offload_run` runs inline when false,
   `streams.c` disables mmap and the fd copy path, PDO/pfsockopen drop persistence. In 23997 the
   analogue of "cannot yield now" is the provider answering `UNSUPPORTED` after the core has already
   built the op, which is too late for these decisions. [read: no such query in
   `php_io_hooks.h`; `php_io_hooks_lock()` only blocks fiber switches during add/remove/dtor.]
2. **Offload of arbitrary blocking C calls to helper threads** (`php_offload_run[_copy]`): session
   GC directory walk, `pclose`, `gethostbyname_r`, blocking file read/write on non-seekable fds,
   `readdir`, anything in plain C. 23997 has only typed ops (file Read/Write/Fsync, getaddrinfo,
   waitpid ...) and performs them in the **Ring** (ior, external library, optional). No generic
   "run this function on a thread" op, and `FILES` capability applies only to regular files.
3. **Handler-by-name ownership** (`php_io_wait_claim/owner`, E_CORE_WARNING on takeover, the
   `can_yield` query bound to the claim). 23997 has one provider per request with
   FAILURE-on-second-install and no name. Not needed for correctness there (per request, no
   threads share it), but our "second runtime told no, with its name" behaviour has no equivalent.
4. **Process-wide, thread-aware installation under ZTS.** Ours: one pointer for the process; each
   PHP thread asks its own scheduler state. 23997: provider in `FG` (per thread/per request); under
   ZTS each thread holds its own, which is simpler, but the queue ids (`ZEND_TLS`), SignalHandle
   (refused under ZTS, commit 9e63288978, partly lifted b71dcdc9a0) and ior ring are per thread
   [read: `php_io_hooks.c:394-401`].
5. **Per-request state interplay with an overlapping-request scheduler.** Everything the PR keeps
   per request lives in `FG(io_*)` in basic_globals (`io_hooks`, `io_registrations`, `io_queue`,
   `io_orphans`, `io_ops_in_flight`, `io_addrinfo`: `php_io_hooks.c:280-615`), reset by
   `php_io_hooks_request_shutdown()` at RSHUTDOWN. In our worker mode several requests are alive
   in one thread and their globals are swapped by `php_request_context_suspend/resume`; `FG(io_*)`
   would have to be registered as per-request state, and the provider (one per thread, ours) would
   have to be re-installed or be independent of FG. Not checked whether `standard.*` isolation
   rows of ours cover `io_*` [unverified]. Also the "stream frozen during op" rule is per
   stream, which is fine for per-request streams but turns persistent streams shared by two
   overlapping requests into a thrown Error rather than our "do not share".
6. **A wait with no descriptor that is not a sleep** (`php_io_wait(-1, 0, 1)` in
   `php_pgsql_async.h` for "wait my turn on a shared connection") — expressible as a Timer op.
   Not a gap.
7. **An fd-readiness wait for libpq / curl-multi from inside a fiber.** Expressible
   (`php_io_poll(NULL, PQsocket(conn), ...)`, Any op for curl), see sections 3 and 5; the gap is only
   the missing freeze/busy guard for a `PGconn` (the PR adds one for streams, curl handles, Socket,
   XMLReader/Writer, mysqlnd) and the can-yield query (1).
8. **The Poll API as a yielding wait.** Ours routes `Context::wait()` through the handler
   (`poll_backend_*.c`); 23997 refuses to (the provider's own wait). A user script running a
   Revolt/ReactPHP loop inside a request: with ours it yields to other requests, with 23997 it
   blocks the thread. Policy conflict, not a missing feature (see 5).
9. **Windows**: neither supports a worker scheduler on Windows (ours: handler is `#ifndef
   PHP_WIN32`); 23997 has a lot of Windows work. Not a need of ours.

### 4.2 What 23997 does that ours does not

1. **Typed completion operations** with deadlines, DONE vs READY vs UNSUPPORTED, result
   validation, `Any`. Ours is `poll()` only.
2. **Syscall first** as a stated rule: no provider round trip when data is already there. Ours
   keeps the old structure of `xp_socket.c` (poll for readability with `php_pollfd_for_yielding`
   before a blocking read when a timeout is set) [read: io-streams diff]; so a read that has data
   still makes one handler call.
3. **getaddrinfo / getnameinfo as operations**, answerable by a userland resolver.
4. **waitpid, sigwait, process and signal handles**, pidfd/kqueue sources (ours polls with WNOHANG
   and sleeps: `php_waitpid_yielding`).
5. **File I/O and fsync through a provider** (with `FILES` capability), via the Ring.
6. **Edge/level registrations** so an epoll-based provider keeps a descriptor armed instead of
   registering and removing it each wait.
7. **Freeze rules** (streams, curl handles, Socket, XMLReader/Writer, mysqlnd connection; "refuse to
   free a stream an op is suspended on"), fiber attribution of stream errors.
8. **Cancellation model**: a provider throws, the op is cancelled/orphaned, buffers stay valid;
   ours cancels by `zend_bailout()` out of the wait and by `aborting` flag in the slot.
9. **Windows** (IOCP, overlapped files and pipes, WSAPoll), **kqueue** sources, **signal-safe**
   restart of interrupted waits.
10. **Userland-writable providers** (`Io\Hooks\Hooks` interface) and the Ring as a library.
11. **Tests**: about 40 test files for the hook behaviours; ours has `io_wait_claim.phpt` and tests
    in the FPM worker series (per `01-io-wait-hook.md`, "No test in this series covers
    `php_offload_run()` directly, curl, ftp ...").
12. **Reviewed edge cases**: behaviour under signals with a PHP handler
    (`php_io_interrupt_pending`), fork in flight, `fclose()` during hook.

---------------------------------------------------------------------------------------------

## 5. Recommendation

### 5.1 Could our call sites be rebased onto 23997, with our scheduler as a provider?

**Mostly for the readiness sites, no for the rest.**

What maps cleanly: stream sockets, TLS, `stream_select`, ext/sockets, curl (including
`curl_multi_select`), sleep, `proc_open`/`proc_close`, plain pipes. For these 23997's call
sites are a superset of ours and already reviewed against fibers; our
`php_scheduler_io_wait()` would become a C provider (`php_io_hooks_ops.run`): on `POLL`/`ANY`/`TIMER`
register fds and deadline with the scheduler, switch the request's fiber out, and return `READY`
with revents (or `TIMEOUT`); for everything else answer `UNSUPPORTED` so the core performs it as
today. The 23997 RFC itself says "a C scheduler becomes a provider of the hooks".
Our handler's semantics (poll-like, early 0 allowed) fit READY-with-retry because syscall-first
re-tries after a wake [read: `php_io_hooks.c:1218-1240`].

What does not map today: everything that is not a stream/socket/curl wait.
pgsql and pdo_pgsql (a large part of the value for database-bound workloads), mysqlnd's own
`select()`, ftp, session flock and GC, `mail()` (its own popen), plain-C blocking calls via
`php_offload_run`, `gethostbyname_r`. These stay our code (calling `php_io_poll(NULL, fd, ...)`
where possible, see 5.2), or stay blocking. The offload pool has no counterpart.

Whether it is wise to wait for 23997: it is a **draft, explicitly "not supposed to be
reviewed"** and will be split into "smaller PRs" [PR body]; the RFC is Under Discussion; it depends
on PR 22538 and on RFC poll_api_additions; the Ring depends on a new external library (ior);
its API is `PHPAPI` but not stable. Rebasing our series onto it now would mean rebasing onto a moving
base of 27k lines with ABI-break label. [read: labels include "ABI break"].

### 5.2 Minimal additions to 23997 that our use would need [proposals, not tested]

1. A **per-call/per-thread "can suspend" query** next to `php_io_hooks_active()`, e.g.
   `php_io_hooks_can_suspend()` answered by an optional `can_suspend` op of `php_io_hooks_ops`
   (so a C provider says "this thread has a scheduler and I am not in a no-switch region"). Without
   it, pgsql/ftp cannot choose between libpq's blocking and non-blocking interface.
2. A **generic Offload op** (`PHP_IO_OP_CALL`: `fn(arg)`, plain-C rules, copy semantics) that a
   provider may run on a thread, or UNSUPPORTED to run inline. This is the abstraction of our
   `php_offload_run_copy`; the Ring could implement it with ior's thread pool.
3. A **public readiness helper without a stream**: `php_io_poll(NULL, fd, events, &dl)` exists, but
   header comments only describe streams; document and test it for extension-owned descriptors
   (libpq, mysqlnd `select`, ftp) and add a "descriptor busy" guard comparable to
   `php_io_stream_busy()` for them (a `PGconn`).
4. **Provider installation outside the per-request lifecycle**, e.g. a way for a SAPI to keep a C provider
   across `php_io_hooks_request_shutdown()` (an `owner`/`persistent` flag and a name), because a
   worker-mode SAPI installs one scheduler for many requests. The RFC currently says a SAPI never
   installs one.
5. A **name** in `php_io_hooks` for the error message when two owners meet (small).
6. Hook points for what 23997 deliberately leaves blocking and we hook: `flock()` / session lock,
   `Io\Poll\Context::wait()` under a flag "yield to the provider when the
   caller is itself inside a request that can suspend". The last is a policy decision for the authors.
7. A `FG(io_*)` registration in our per-request state registry (our side, not theirs).

### 5.3 What would be dropped on our side if we adopted it

Replaced by 23997: `php_pollfd_for_yielding` in `main/network.c`/`xp_socket.c`/`xp_ssl.c`;
`stream_select_yielding`; our `sockets.c` changes; curl `php_curl_multi_wait_yielding`; the
`php_io_sleep_ns` code in `basic_functions.c`; `php_waitpid_yielding` for `proc_open`; the poll
backends' `php_poll_yield_wait` (conflict, see 3 "Poll API"); `php_network_getaddrinfo` helper
thread for getaddrinfo (only if the provider performs it). Kept: `php_offload.*`, `php_flock_yielding`,
pgsql/pdo_pgsql async, session, mysqlnd_select, ftp, PDO persistence rule, orphan reaping, mail. The
claim/owner layer would become the provider-registration failure.

### 5.4 Overlap and conflict

27 non-test files are touched by both (ours: the five branches vs base a994c624f0; theirs: PR file
list). Overlap [read, computed]:

`configure.ac`, `win32/build/config.w32`, `main/network.c`, `main/php_network.h`,
`main/streams/{plain_wrapper,streams,xp_socket}.c`, `ext/openssl/xp_ssl.c`,
`ext/standard/{basic_functions,dns,exec,mail,proc_open,streamsfuncs}.c`,
`ext/sockets/{sockets.c,sendrecvmsg.c,php_sockets.h}`, `ext/mysqlnd/mysqlnd_connection.c`,
`ext/curl/{interface.c,multi.c,curl_private.h}`,
`main/poll/{php_poll_internal.h,poll_core.c,poll_backend_epoll.c,poll_backend_eventport.c,
poll_backend_kqueue.c,poll_backend_poll.c}`.

Ours only (no PR counterpart): `main/offload.c`, `main/php_offload.h`, `ext/session/mod_files.c`,
`ext/ftp/ftp.c`, `ext/pdo/pdo_dbh.c`, `ext/pgsql/*`, `ext/pdo_pgsql/*`, `ext/bz2/bz2.c`,
`ext/sockets/sockaddr_conv.c`, `ext/standard/{exec.h,fsock.c}`, `ext/zend_test/*`.

The conflicts are textual and semantic in nearly every overlapping file: both replace the same
`php_pollfd_for` / `poll()` / blocking calls in the same functions (`network.c` accept loop,
connect, `getaddrinfo`; `xp_socket.c` read/write; `plain_wrapper.c` read/write/pclose/flock;
`streamsfuncs.c` `stream_select`; `sockets.c`; curl `curl_exec`; `dns.c`; `exec.c`;
`proc_open.c`). Semantically: both change `main/network.c`'s accept and name lookup,
`plain_wrapper.c`'s read/write ladders, and both make internal descriptor-mode changes
(23997: internally non-blocking descriptors; ours: MSG_DONTWAIT per call), so they cannot be
merged mechanically; one has to be rewritten onto the other. Poll backends: ours routes the wait
through the handler, theirs adds sources/handles and restarts of interrupted waits.

### 5.5 Risks

- **Moving target / acceptance risk** (draft PoC, RFC under discussion, 27k lines, ABI-break label,
  depends on 22538 and on a new vendored library). [read]
- **SAPI policy:** the RFC assumes "hooks are per request, a SAPI never installs one". A worker
  SAPI needs a provider that outlives requests. Needs the authors' agreement (question 1).
- **FG(io_*) per request vs several live requests per thread.** If provider state is not saved and
  restored per request by our registry, ops, registrations and the poll queue of request A are
  seen by B; and `php_io_hooks_request_shutdown()` at request A's end would tear down state that
  B uses [unverified, from reading `php_io_hooks.c:521-575`].
- **Freeze semantics vs persistent resources**: sharing a persistent stream (pfsockopen, PDO) across
  overlapping requests becomes an Error rather than silent non-sharing.
- **Behavioural change without a provider**: descriptors are non-blocking inside PHP; mixing
  with extensions that assume blocking sockets (the PR needed commits d48f279359, 4d9ce4fe22 for
  ext/sockets and "give descriptors back in blocking mode").
- **Hot path cost** with a provider: each op builds a `php_io_op` and a result, plus a
  registration lookup (`php_io_register_stream`); not measured. Ours is a pointer call to poll(). [unverified]
- **ZTS**: PR keeps the provider in FG (per thread) and refuses SignalHandle under ZTS in
  parts; ours has one process-wide handler. Mixed use is untested.
- **Our evidence** for ours is on Linux aarch64 NTS/ZTS only (per `01-io-wait-hook.md`);
  nothing here was built or run against the PR.
- Both PRs hook `php_io_wait`-like sites in the same lines. If they land in php-src from two
  authors, the later one pays a rebase of about 20 files.

---------------------------------------------------------------------------------------------

## 6. Questions for the 23997 authors

1. Is a C provider that lives for the whole process (one scheduler for a worker SAPI) in scope? Today
   `php_io_hooks_request_shutdown()` drops it every request and the RFC says a SAPI never installs
   one. What is the intended lifetime for a runtime that runs several requests in one thread?
2. Per request state: with several requests alive in one thread (fibers, each its own request),
   which of `FG(io_hooks)`, `io_registrations`, `io_queue`, `io_orphans` are meant to be per request
   and which per thread? Would you accept them being registered with a request-state registry?
3. Is there a planned "can this call suspend" query (per thread/fiber) for extensions that must
   choose between a blocking and a non-blocking client interface (libpq)?
4. Is a generic "run this plain-C function on a helper thread" operation in scope (our
   `php_offload_run_copy`), or will blocking calls without a typed op stay blocking? Can ior's thread
   pool offer it?
5. pgsql and other extensions with their own descriptors: is `php_io_poll(NULL, fd, ...)` a supported
   public entry for them, and how should a handle be frozen (a PGconn)?
6. `Io\Poll\Context::wait()` not being a hook point: is there a way for a provider to opt in so an
   event loop run by a request does not block other requests?
7. Why is `flock()` and session locking excluded, and would patches that hook them
   (poll with NB and a Timer op) be welcome?
8. Is the ior dependency final (bundled, vendored, or an external library), and can the hooks and
   the poll queue be reviewed and merged without it (the PR body says smaller PRs will follow; which order)?
9. Is the internal switch of descriptors to non-blocking mode (commits ef87bb5c96, f9d60f1458,
   181c333690) meant to be unconditional, and how are third-party extensions that share
   descriptors expected to cope?
10. ZTS: `FG` per thread means one provider per thread; is a process-wide provider expected to be an
    extension's own business? Are SignalHandle and the ring intended to work under ZTS?
11. How do you expect the Scheduler ABI work (PR 22561) and this provider interface to relate,
    since both want to own "what runs while a call waits"?
12. Request abort (client gone, `request_terminate_timeout`, bailout) while an op is in flight:
    what is the guaranteed state of the stream and of the provider's queue after `zend_bailout()`?

---------------------------------------------------------------------------------------------

## 7. Verification limits

- No build, no test run; nothing was compiled against the PR.
- `ext/mysqlnd` read paths, `php_network_gethostbyname` (`gethostbyname_r`) and the contents of the
  6 PR reviews were not traced or read.
- Whether our `standard.*` isolation rows cover `FG(io_*)` was not checked.
- The group sizes in section 1.1 are estimates built from commit sizes; the per-commit sizes
  themselves are exact (`commit_sizes.txt`).
- Statements about what ior can do are from the PR's header comments only; ior itself was not read.
