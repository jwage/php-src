# Suspension points (async worker mode)

Rewritten 2026-12-14 for the IO layer on the API of php/php-src pull request 23997 (a provider
parks the wait; see `IO-HOOK.md`). Checked against `fpm-async` c54a83ca3c.

In async worker mode (`worker.concurrency` above 1) a request can be set aside
and another one run at a fixed set of places. Everywhere else a request runs
until it ends or reaches one of those places: nothing preempts it. This page
lists the places, says what is tested, and says which state is switched with the
request and which is not.

It is derived from `BLOCKING-IO.md` and checked against the code at the tip of
`fpm-async`. Where the two differ the code wins and the difference is listed in
the section "Differences from BLOCKING-IO.md". Links to other pages and to tests
resolve on `fpm-async`, not on the documentation branch that holds this page.

Labels: **[code]** read in the source at the file named; **[test]** exercised by
the test named; **[no test]** the behaviour is documented but no test on this
branch fails if it breaks; **[unknown]** not checked. Whether a named test passes on the
rebuilt stack was not re-run for this page (`REVIEW-DEFERRED.md`).

## What "suspend" means

A request runs in its own fiber context, created by the scheduler
(`main/php_scheduler.c`). It suspends in exactly one way: the code that waits describes the wait as
an IO operation and the scheduler, installed as the thread's IO provider, records the descriptors
and the deadline in the request's slot, saves the request's state, and switches back to the
scheduler's loop. The loop polls the descriptors of all parked requests and resumes a request
when one of its descriptors is ready or its deadline has passed [code: `php_scheduler_io_run()`,
`php_scheduler_suspend()`].

There is no other way. In particular nothing suspends a request on a timer, on
a count of opcodes, or at a function call. Userland code cannot suspend a request
(no new PHP function is involved); it only does so through a call from the list
below.

Three kinds of wait reach the provider:

| Kind | How it is built | Cost to others |
|---|---|---|
| **poll** | The caller makes an operation (`php_io_poll()`, `php_pollfd_for_io()`, `php_io_sleep()`, `php_io_recv()` and the other wrappers, `php_io_waitpid()`); a data operation reaches the provider after the syscall would block | None while parked |
| **poll with a pause** | `flock` and `waitpid` try without blocking, then wait with a Timer operation for 1 ms, growing to 50 ms, and try again (`php_flock_yielding()`, `php_waitpid_yielding()` in `main/offload.c`) | None; no helper thread held |
| **helper thread** | `php_offload_run()` / `php_offload_run_copy()` run the call on a thread of a small pool (4 by default, `worker.max_helper_threads`) while the request is parked; the scheduler also runs GetAddrInfo and GetNameInfo operations this way | Uses a pool thread; jobs queue when all are busy |

## When a call does not suspend

A call in the list below still waits as the core does (blocking, holding the whole child)
when any of these holds [code: `php_scheduler_io_run()`, `php_scheduler_can_yield()`]:

1. No provider is installed (classic FPM, or any SAPI that does not use the scheduler).
2. The caller is a PHP thread that has no scheduler (the provider is per thread). Threads of
   ext-parallel are the example: they get blocking calls and no helper threads, and
   `php_io_can_yield()` is false there. [test: `worker-parallel-thread-io.phpt`,
   `worker-parallel-offload.phpt`]
3. The call is made outside a request (between requests, in the worker script's boot, or in the
   scheduler's own code). One special case: while the scheduler finishes a response, a wait for
   `POLLOUT` outside a request fails at once with `ETIMEDOUT`, so a client that does not take the
   rest of its response is dropped rather than waited for.
4. The engine has blocked fiber switching: while a tick function runs, while pcntl
   signal handlers run, and after fiber shutdown (`zend_fiber_switch_block()` calls
   in `Zend/zend_vm_def.h` ZEND_TICKS, `ext/pcntl/pcntl.c`, `Zend/zend_fibers.c`). [code]; no test
   makes a call from a tick function or signal handler [no test].
5. The request is being aborted: its waits fail with `ECANCELED` and the unwind exception pending
   (this is not "does not suspend"; it is listed because the call returns at once). [code]

For a request that is running (case 4), the scheduler calls the `wait_not_yielding` callback once
per request the first time a wait could not give way. FPM's callback logs at debug level only
(`fpm_async_wait_not_yielding()` in `sapi/fpm/fpm/fpm_worker.c`) [code]; no test checks it
[no test]. This is separate from `worker.blocking_warning_ms`, which logs a request that ran that
long without waiting while others were waiting [test: `worker-async-blocking-warning.phpt`].

## The list

Mechanism: P poll, PP poll with a pause, T helper thread, D direct (does not
suspend, may block the child). "Test" names a test in `sapi/fpm/tests/` (or `ext/`) that covers
a suspension at that call; `*_io_provider*`, `*_io_hooks*` and `io_wait_*` tests in `ext/` run the
call against a test provider, not the scheduler.

### Request and response

| Place | Mech | Code | Test |
|---|---|---|---|
| Reading the request headers and body from the client | P | `read_request` runs inside the fiber (`php_scheduler_execute()`); `main/fastcgi.c` waits with `php_io_poll()` | `worker-async-slow-form.phpt`, `worker-async-overlap.phpt` |
| Writing the response | P | The response is sent in the request's own fiber; `fastcgi.c` waits for `POLLOUT` | `worker-async-slow-reader.phpt`, `worker-async-buffered-reader.phpt` |
| `fastcgi_finish_request()` | P | as above | `worker-async-finish-request.phpt` |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | P | `ext/standard/basic_functions.c`: a Timer operation (`php_io_sleep()`), waited again until the deadline when the provider returns early | `worker-async-sleeps.phpt`; `ext/standard/tests/general_functions/sleep_io_provider*.phpt` |
| `stream_select` | P | `ext/standard/streamsfuncs.c`: `php_select_yielding()` when a provider is installed | `worker-async-sleeps.phpt` (`how=select`), `stream_select_io_provider.phpt` |

### Streams and sockets

| Place | Mech | Code | Test |
|---|---|---|---|
| Stream sockets: connect, read, write, accept | P | `main/network.c` (`php_pollfd_for_io()`, `php_network_connect_socket()`), `main/streams/xp_socket.c` | `worker-io-socket.phpt`, `worker-async-overlap.phpt`, `worker-async-soap.phpt`; `ext/standard/tests/streams/io_hooks_socket_*.phpt` |
| `stream_socket_recvfrom/sendto/accept`, `fwrite` on a socket with no timeout | P | `xp_socket.c` | `worker-io-socket.phpt` |
| TLS handshake, read, write (`ssl://`, `tls://`) | P | `ext/openssl/xp_ssl.c` (every wait result checked) | `ext/openssl/tests/io_hooks_tls_waits.phpt` (test provider); no `worker-*` test [no test] |
| Host name lookups (`gethostbyname`, `gethostbynamel`, `gethostbyaddr`, connects by name, `socket_addrinfo_lookup`) | T | GetAddrInfo / GetNameInfo operations: `main/network.c` (`php_io_getaddrinfo()`), `ext/standard/dns.c` (`php_io_getnameinfo()`), `ext/sockets/sockaddr_conv.c`; the scheduler runs them with `php_offload_run()` | `worker-io-gethostbyaddr.phpt`, `worker-io-pg-dns.phpt`; `ext/standard/tests/network/dns_io_hooks*.phpt` |
| `dns_get_record`, `dns_check_record`, `getmxrr` | T | `ext/standard/dns.c` (`php_offload_run_copy()`, commit 4b8ee2a5147 on `topic/fpm-worker`) | `worker-io-dns-records.phpt` |
| `socket_read/write/recv/send/accept/connect/select` and relatives (ext/sockets) | P | `ext/sockets/sockets.c`, through `php_io_poll_ex()`, `php_io_recv_ex()` and the other `_ex` wrappers | `worker-async-sockets.phpt`, `worker-io-sockets.phpt`; `ext/sockets/tests/socket_io_hooks_*.phpt` |
| `mysqli_poll()` | P | `ext/mysqlnd/mysqlnd_connection.c` (`php_select_yielding()`) | `worker-io-mysqli-poll.phpt`, `mysqli_poll_io_provider.phpt` |
| mysqli queries (mysqlnd, over stream sockets) | P | via the stream rows above | no test makes a query [no test] |
| `Io\Poll\Context::wait()`, epoll and poll backends | P | `php_poll_yield_wait` in `main/poll/poll_backend_epoll.c`, `poll_backend_poll.c` (commit af7184f3f0 on `topic/fpm-worker`) | `ext/standard/tests/poll/poll_wait_scheduler.phpt`, `worker-io-io-poll.phpt` (Linux) |
| `Io\Poll\Context::wait()`, kqueue, event ports, WSAPoll backends | P (not run) | same change in the kqueue and event-port backends; WSAPoll not changed | [no test]; compile-checked at most |
| `pfsockopen`, `STREAM_CLIENT_PERSISTENT` | policy | where `php_io_can_yield()` a plain connection is opened instead of a shared one | `ext/zend_test/tests/io_policies/persistent_sockets.phpt`, `worker-io-persistent.phpt` |
| `ftp_*` (connect, transfers) | P | `ext/ftp/ftp.c` (`php_io_poll()`) | `ext/ftp/tests/ftp_io_provider.phpt` (test provider); no `worker-*` test [no test] |
| `curl_exec`, `curl_multi_exec` with `curl_multi_select` | P | `ext/curl/interface.c`, `multi.c`: `curl_multi_socket_action()` and one Any operation | `ext/curl/tests/curl_exec_io_provider*.phpt` (test provider); inside a parallel thread only: `worker-parallel-thread-io.phpt` |
| `pg_*`, `PDO_PGSQL` | P, T | `ext/pgsql/php_pgsql_async.h`, `ext/pdo_pgsql/pgsql_driver.c`; connect, reset and cancel on a helper thread | `ext/pgsql/tests/io_wait_*.phpt`, `ext/pdo_pgsql/tests/io_wait_*.phpt`, `worker-io-pg-*.phpt` |

### Files, pipes, processes

| Place | Mech | Code | Test |
|---|---|---|---|
| Reading a regular file | D or T | `main/streams/plain_wrapper.c`: on Linux `preadv2(RWF_NOWAIT)`; data not in the page cache goes to a helper thread (`php_offload_run_copy()`); where `RWF_NOWAIT` is refused (NFS, FUSE, `O_DIRECT`) the read is direct | `ext/standard/tests/streams/stdio_offload_*.phpt` |
| Writing a regular file | D | direct | [no test] |
| Reading a pipe, terminal or device (`proc_open`, `popen`, `php://stdin`) | P | `plain_wrapper.c` (`php_pollfd_for_io()` unless the descriptor is non-blocking) | `worker-async-pipe-read.phpt`, `ext/standard/tests/streams/io_hooks_pipe_waits.phpt` |
| Writing a pipe or FIFO | P | `plain_wrapper.c`: waits for room (`php_pollfd_for_io()`) and writes what fits | `io_hooks_pipe_waits.phpt` |
| Writing a terminal, device or socket descriptor opened as a plain stream | T | `plain_wrapper.c` (`php_stdio_io_offload()` over `php_offload_run_copy()`) | `worker-io-pipe-write-pool.phpt`; the pool itself: `worker-async-offload.phpt` (uses `zend_test_offload_sleep()`) |
| `copy()`, `stream_copy_to_stream()`, `readfile()`, `fpassthru()` | as the streams involved | with a provider installed: no file mapping, and no fd-level copy when either side is a socket or pipe; read in chunks through the streams. Between two plain files the fd-level copy is kept | `worker-io-copy.phpt` |
| `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`, `bzopen`, `compress.bzip2://` | P (stream source), D (plain file) | `ext/zlib` and `ext/bz2` have no IO change; a socket or pipe source is read through the streams | `worker-io-compress.phpt` (earlier layout; not re-run) |
| `flock`, session file locks | PP | `php_flock_yielding()` (`main/offload.c`, `plain_wrapper.c`, `ext/session/mod_files.c`) | `worker-async-flock-pool.phpt`, `worker-async-session.phpt`, `ext/standard/tests/file/flock_yielding.phpt` |
| `exec`, `shell_exec`, `system`, `passthru`, backticks, `proc_close` | P | started with a spawn that gives the process id, output read through the streams, exit awaited with a WaitPid operation (`php_io_waitpid()`); without `PHP_EXEC_SPAWN`, `popen()` and the final `pclose()` on a pool thread | `ext/standard/tests/general_functions/exec_io_provider*.phpt`, `worker-io-helper-pool.phpt` |
| `popen` handle closed with `pclose` | T | holds one pool thread while the command runs | `worker-io-helper-pool.phpt` |
| `mail()` | P | `ext/standard/mail.c` (`php_io_write()`, WaitPid) | `worker-io-mail.phpt`, `mail_io_provider*.phpt` |
| Session file garbage collection | T | `ext/session/mod_files.c` (`php_offload_run_copy()`) | `worker-io-session-gc.phpt` |
| `zend_test_offload_sleep()` (test helper) | T | `ext/zend_test/test.c` | `worker-async-offload.phpt` |

## Places that block the whole child

No provider operation, no suspension. These are listed so that a reader does not look for one.

| Place | Why | Test |
|---|---|---|
| CPU-bound PHP: regex, JSON, sorting, hashing, image work | PHP does not preempt | `worker-async-blocking-warning.phpt` covers the log line, not a measurement |
| `include` / `require` of a file not yet compiled | compile on first use; opcache avoids it after the first request | [no test] |
| Libraries that do their own IO: ldap, snmp, odbc, oci8, imap, memcached, sqlite on a slow disk, PECL clients with their own sockets | the library blocks | [no test] |
| ext-parallel `Future::value()`, `Channel::recv()`, blocking `Events::poll()`, destroying a `Runtime` with a task running | condition variables inside the extension | `worker-parallel-blocking-wait.phpt` |
| mysqli `p:` persistent connections | not covered by the persistent rule | [no test] |
| A request whose wait fell into one of the "does not suspend" cases above | the core's own wait | [no test] |

## What is switched with a request, and what is not

At every suspension the scheduler first lets the SAPI save its own per-request
data (`suspend` callback; for FPM the FastCGI connection and bookkeeping), then
saves the registry state of the request (`php_request_context_suspend()`); on the
way back it restores the same in the reverse order [code: `php_scheduler_suspend()`].
The complete, generated list is the registry table in `ISOLATION.md`, which
`php -d extension=zend_test sapi/fpm/docs/isolation-table.php --check` compares with
the code. The list here is the short form.

**Switched (each request has its own):** `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`,
`$_SERVER`, `$_REQUEST`, `$_SESSION`, the `php://input` body; output buffers and
headers; `ini_set()` values and what depends on them; shutdown functions; error
and exception handlers and their stacks; `error_get_last()`; autoloaders;
`mt_rand()`, `rand()`, `lcg_value()` and the GMP random state; the default timezone
and `DateTime::getLastErrors()`; `preg_last_error()`; `json_last_error()`; mbstring
encodings and detect order; intl's last error; stream wrappers and filters
registered by userland, the default stream context and the default `opendir()`
handle; sessions; libxml error handling and SOAP call state; pgsql connections of the
request; the working directory (put back for a request that called `chdir()`).
Tests: `worker-async-isolation.phpt`, `worker-async-state-overlap.phpt`,
`worker-async-random.phpt`, `worker-async-session.phpt`,
`worker-async-session-handler.phpt`, `worker-async-libxml.phpt`,
`worker-async-ini-headers-sent.phpt`, `worker-async-body-file.phpt`,
`worker-async-access-log.phpt`; `ext/zend_test/tests/request_state_conformance.phpt`
checks every registry entry.

**Shared (one copy for all requests of a child; keep request data out):**
functions, classes, interfaces, enums, `define()`/`const` constants, static
properties and static variables, `include_once` tracking, objects held by the
worker script (kernel, container, connections), `$GLOBALS` set by the worker script,
`$_ENV` (filled while the script boots), persistent connections and resources,
opcache.

**Process-wide (shared while requests overlap; put back at the end of a request
only when no other request is in flight):** signals, `nice`, user id, `setlocale()`,
`umask()`, `putenv()`, `assert_options()`, tick functions, the syslog identity,
gettext's text domain, `socket_last_error()`, the tidy output flag. The options of
`mb_ereg*` and `mb_regex_set_options()` are never put back. The FPM scoreboard has
one record per child and shows the request that wrote last.

**Limits that are per child, not per request:** `memory_limit`; the helper-thread
pool; `request_terminate_timeout` ends a waiting request alone but cannot stop one
that never gives way. `max_execution_time` is counted per scheduling slice, that is
per stretch between suspensions, not per request.

**Not isolated at all:** application state in shared objects. Measured with a
Symfony 7 application: 0 of 300 overlapping requests saw their own `RequestStack` in
a shared kernel (`ISOLATION.md`, "Frameworks"). A crash, an out-of-memory error
or a long CPU burst in one request affects every request of the child
(`THREAT-MODEL.md`).

## Differences from BLOCKING-IO.md

None known as of this rewrite: both pages were rewritten together from the code. Two points the
code settles that older text of the branches contradicts: `Io\Poll\Context::wait()` yields on
`topic/fpm-worker` and above (see the table), and the `res_search` DNS functions run on a helper
thread (`UPGRADING.INTERNALS` still says they block).

## Not known

1. A hooked call made from inside a userland `Fiber` that the request created:
   the scheduler switches from whatever fiber is current back to its loop
   (the scheduler switches from `EG(current_fiber_context)`).
   Checked on 2026-12-13: 4 requests, each waiting 300 ms inside a `Fiber`, a
   `Fiber` in a `Fiber`, and a `Fiber` that suspends itself after its wait, all
   overlapped (`worker-async-userland-fiber.phpt`, `ECOSYSTEM-COMPATIBILITY.md`).
   A `Fiber` parked in a call that waits cannot be resumed by another request
   (`FiberError`). What is not checked: a wait in a `Fiber` while the request is
   unwound (the client abort and `request_terminate_timeout` were run by hand,
   not in a test).
2. A call made from a destructor, a shutdown function, an output handler or an
   error handler: they run in the request's context, so the same rules should
   apply; tests cover the isolation of handlers and shutdown functions
   (`worker-request-cleanup.phpt`), not a wait inside them [unknown]. A destructor
   run by the garbage collector runs in the engine's destructor fiber
   (`GC_G(dtor_fiber)` in `Zend/zend_gc.c`); whether a wait there suspends the
   request, or is refused, was not checked [unknown]. The FPM debug message says a
   fiber switch is not allowed "in a destructor or the garbage collector", but the
   only places in the tree that block switching are tick functions, pcntl signal
   handlers and fiber shutdown [code]; the two statements do not agree. Seen by
   hand on 2026-12-13: a destructor that waits, run by `gc_collect_cycles()` in
   one request, waited inside that request and held it up (4 requests with three
   150 ms destructors each took 1840 ms, not about 450 ms) [run, no test].
3. PHP signal handlers (pcntl) while a request is parked [unknown].
4. TLS, ftp, curl and mysqli query waits under the scheduler: covered by tests against a test
   provider (see the table) or not at all; no `worker-*` test runs them.
5. Cold regular-file reads on a helper thread, and their ordering against other
   jobs in the pool [no test].
6. Windows, and the kqueue, event-port and WSAPoll poll backends [unknown]. The earlier text of this
   page said a hooked call from a destructor was refused by an FPM debug message; that message and
   the code still disagree.

## How to check a call yourself

Run it in two overlapping requests and compare wall time: the total should be
close to one request, not two. The tests above do this with
`sapi/fpm/tests/worker-io.inc` (`worker_io_overlap()` and
`worker_io_served_meanwhile()`); copy one of them for a call that is not listed.
