# Suspension points (async worker mode)

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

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
branch fails if it breaks; **[unknown]** not checked.

## What "suspend" means

A request runs in its own fiber context, created by the scheduler
(`main/php_scheduler.c`). It suspends in exactly one way: the code that waits calls
the IO wait handler, `php_scheduler_io_wait()`, which records the descriptors and
a deadline in the request's slot, saves the request's state, and switches back to
the scheduler's loop. The loop polls the descriptors of all parked requests and
resumes a request when one of its descriptors is ready or its deadline has passed
[code: `php_scheduler_io_wait()`, `php_scheduler_suspend()`].

There is no other way. In particular nothing suspends a request on a timer, on
a count of opcodes, or at a function call. Userland code cannot suspend a request
(no new PHP function is involved); it only does so through a call from the list
below.

Three kinds of wait reach the handler:

| Kind | How it is built | Cost to others |
|---|---|---|
| **poll** | The caller passes descriptors and events (`php_io_wait()`, `php_pollfd_for_yielding()`, or the handler directly) | None while parked |
| **poll with a pause** | `flock` and `waitpid` try without blocking, then wait through the handler for 1 ms, growing to 50 ms, and try again (`php_offload_pause()` in `main/offload.c`) | None; no helper thread held |
| **helper thread** | `php_offload_run()` / `php_offload_run_copy()` run the call on a thread of a small pool (4 by default, `worker.max_helper_threads`) while the request is parked | Uses a pool thread; jobs queue when all are busy |

## When a hooked call does not suspend

A call in the list below still waits like plain `poll()`, holding the whole child,
when any of these holds [code: `php_scheduler_io_wait()`, `php_scheduler_can_yield()`]:

1. No handler is installed (classic FPM, or any SAPI that does not use the
   scheduler).
2. The caller is a PHP thread that has no scheduler. Threads of ext-parallel are
   the example: they get plain blocking calls and no helper threads. [test:
   `worker-parallel-thread-io.phpt`, `worker-parallel-offload.phpt`]
3. The call is made outside a request (between requests, in the worker script's
   boot, or in the scheduler's own code). One special case: while the scheduler
   finishes a response, a wait for `POLLOUT` outside a request returns at once with
   no events, so a client that does not take the rest of its response is dropped
   rather than waited for (`php_scheduler_io_wait()`).
4. The engine has blocked fiber switching: while a tick function runs, while pcntl
   signal handlers run, and after fiber shutdown (`zend_fiber_switch_block()` calls
   in `Zend/zend_vm_def.h` ZEND_TICKS, `ext/pcntl/pcntl.c`, `Zend/zend_fibers.c`).
   [code]; no test makes a hooked call from a tick function or signal handler
   [no test].
5. The request is being aborted (`slot->aborting`). [code]

For a request that is running (cases 4 and part of 5), the scheduler calls the
`wait_not_yielding` callback once per request the first time a wait could not give
way. FPM's callback logs at debug level only (`fpm_async_wait_not_yielding()` in
`sapi/fpm/fpm/fpm_worker.c`) [code]; no test checks it [no test]. This is separate
from `worker.blocking_warning_ms`, which logs a request that ran that long without
waiting while others were waiting [test: `worker-async-blocking-warning.phpt`].

## The list

Mechanism: P poll, PP poll with a pause, T helper thread, D direct (does not
suspend, may block the child). "On this branch" says whether a test in
`sapi/fpm/tests/` (or `ext/`) covers a suspension at that call.

### Request and response

| Place | Mech | Code | Test |
|---|---|---|---|
| Reading the request headers and body from the client | P | `read_request` runs inside the fiber (`php_scheduler_execute()`); `main/fastcgi.c` waits with `php_io_wait(fd, POLLIN, ...)` | `worker-async-slow-form.phpt`, `worker-async-silent-client.phpt`, `worker-async-trickle.phpt`, `worker-slow-body.phpt` |
| Writing the response | P | The response is sent in the request's own fiber; `fastcgi.c` waits `php_io_wait(fd, POLLOUT, 60000)` | `worker-async-slow-reader.phpt`, `worker-async-buffered-reader.phpt` |
| `fastcgi_finish_request()` | P | as above | `worker-async-finish-request.phpt` |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | P | `ext/standard/basic_functions.c` calls the handler with no descriptors, and again until the deadline when it returns early | `worker-async-sleeps.phpt`; handler returning early: `ext/standard/tests/general_functions/sleep_io_wait_handler_returns_early.phpt` |
| `stream_select` | P | `ext/standard/streamsfuncs.c` | `worker-async-sleeps.phpt` (`how=select`) |

### Streams and sockets

| Place | Mech | Code | Test |
|---|---|---|---|
| Stream sockets: connect, read, write, accept | P | `main/network.c` (`php_pollfd_for_yielding`), `main/streams/xp_socket.c` | `worker-io-socket.phpt`, `worker-async-overlap.phpt`, `worker-async-soap.phpt` |
| `stream_socket_recvfrom/sendto/accept`, `fwrite` on a socket with no timeout | P | `xp_socket.c` | `worker-io-socket.phpt` |
| TLS handshake, read, write (`ssl://`, `tls://`) | P | `ext/openssl/xp_ssl.c` | [no test] |
| Host name lookups (`gethostbyname`, `gethostbynamel`, `gethostbyaddr`, connects by name, `socket_addrinfo_lookup`) | T | `main/network.c` (`php_offload_run_copy`), `ext/standard/dns.c`, `ext/sockets/sockaddr_conv.c` | `worker-async-dns.phpt` (opt in, needs a resolver that does not answer), `worker-async-dns-concurrent.phpt`, `worker-io-gethostbyaddr.phpt`, `worker-io-sockets.phpt` |
| `dns_get_record`, `dns_check_record`, `getmxrr` | T | `ext/standard/dns.c` | `worker-io-dns-records.phpt` |
| `socket_read/write/recv/send/accept/connect/select` and relatives (ext/sockets) | P | `ext/sockets/sockets.c` (`socket_select` goes to the handler directly, line 805) | `worker-async-sockets.phpt`, `worker-io-sockets.phpt` |
| `mysqli_poll()` | P | `ext/mysqlnd/mysqlnd_connection.c` | `worker-io-mysqli-poll.phpt` |
| mysqli queries (mysqlnd, over stream sockets) | P | via the stream rows above | no test makes a query; only the poll and a persistent-link test: [no test] |
| `Io\Poll\Context::wait()`, epoll and poll backends | P | `main/poll/poll_backend_epoll.c`, `poll_backend_poll.c` | `worker-io-io-poll.phpt` (Linux) |
| `Io\Poll\Context::wait()`, kqueue, event ports, WSAPoll backends | D | not changed | [no test] |
| `pfsockopen`, `STREAM_CLIENT_PERSISTENT` | P | persistent streams are not shared between requests of a child: a plain connection is opened | `worker-io-persistent.phpt` |
| `ftp_*` (connect, transfers) | P | `ext/ftp/ftp.c` | [no test] |
| `curl_exec`, `curl_multi_exec` with `curl_multi_select` | P | `ext/curl/interface.c` (handler called with libcurl's descriptors) | [no test on this branch]; inside a parallel thread only: `worker-parallel-thread-io.phpt` |
| `pg_*`, `PDO_PGSQL` | P | `ext/pgsql/php_pgsql_async.h`, `ext/pdo_pgsql/pgsql_driver.c` | [no test on this branch]; the tests for these live on `topic/io-pgsql` (named in `BRANCHES.md`) and are not part of what this page checked |

### Files, pipes, processes

| Place | Mech | Code | Test |
|---|---|---|---|
| Reading a regular file | D or T | `main/streams/plain_wrapper.c`: on Linux `preadv2(RWF_NOWAIT)`; data not in the page cache goes to a helper thread; where `RWF_NOWAIT` is refused (NFS, FUSE, `O_DIRECT`) the read is direct and can block that file only. Other platforms: direct | [no test] for the cold path; the copy and `readfile` tests run through it: `worker-io-copy.phpt`, `worker-io-passthru.phpt` |
| Writing a regular file | D | direct | [no test] |
| Reading a pipe, terminal or device (`proc_open`, `popen`, `php://stdin`) | P | `plain_wrapper.c` (`php_io_wait(fd, POLLIN, -1)` unless the descriptor is non-blocking) | `worker-async-pipe-read.phpt`, `worker-async-pipe-nonblocking.phpt` |
| Writing a pipe | T | `plain_wrapper.c` (`php_offload_run_copy`) | [no test] for a pipe write; the thread pool itself: `worker-async-offload.phpt` (uses `zend_test_offload_sleep()`), `worker-io-helper-pool.phpt` (`pclose` queueing) |
| `copy()`, `stream_copy_to_stream()`, `readfile()`, `fpassthru()` | as the streams involved | read in chunks through the streams; no `copy_file_range`, `sendfile`, `splice` or file mapping in async mode | `worker-io-copy.phpt`, `worker-io-passthru.phpt` |
| `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`, `bzopen`, `compress.bzip2://` | P then D | a socket or pipe source is first read through the streams into a temporary file; a plain file and every write are read or written by the library directly | `worker-io-compress.phpt` |
| `flock`, session file locks | PP | `php_flock_yielding()` (`main/offload.c`, `plain_wrapper.c`, `ext/session/mod_files.c`) | `worker-async-flock-pool.phpt`, `worker-async-session.phpt` |
| `exec`, `shell_exec`, `system`, `passthru`, backticks, `proc_close` | P + PP | started with a spawn that gives the process id, output read through the hook, exit awaited with `php_waitpid_yielding()`; without the spawn support the family falls back to `popen()` and `pclose()` (T) | `worker-io-helper-pool.phpt` (`exec`, `shell_exec`) |
| `popen` handle closed with `pclose` | T | holds one pool thread while the command runs | `worker-io-helper-pool.phpt` |
| `mail()` | P + PP | `ext/standard/mail.c` | `worker-io-mail.phpt` |
| Session file garbage collection | T | `ext/session/mod_files.c` (`php_offload_run_copy`) | `worker-io-session-gc.phpt` |
| `zend_test_offload_sleep()` (test helper) | T | `ext/zend_test/test.c` | `worker-async-offload.phpt` |

## Places that block the whole child

No hook, no suspension. These are listed so that a reader does not look for one.

| Place | Why | Test |
|---|---|---|
| CPU-bound PHP: regex, JSON, sorting, hashing, image work | PHP does not preempt | `worker-async-blocking-warning.phpt` covers the log line, not a measurement |
| `include` / `require` of a file not yet compiled | compile on first use; opcache avoids it after the first request | [no test] |
| Libraries that do their own IO: ldap, snmp, odbc, oci8, imap, memcached, sqlite on a slow disk, PECL clients with their own sockets | the library blocks; no hook | [no test] |
| Plain-file I/O where the library reads the descriptor itself (`gzopen` of a file, `bzopen`) | see the table above | [no test] |
| ext-parallel `Future::value()`, `Channel::recv()`, blocking `Events::poll()`, destroying a `Runtime` with a task running | condition variables inside the extension | `worker-parallel-blocking-wait.phpt` |
| Persistent resources used while another request holds them | not shared: each request opens its own | `worker-io-persistent.phpt` |
| A request whose wait fell into one of the "does not suspend" cases above | plain `poll()` | [no test] |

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

- `BLOCKING-IO.md` says helper threads number "at most 4". The pool size is
  `worker.max_helper_threads` (default 4, configurable) [code: `offload_max`
  default in `main/offload.c`, the directive in `sapi/fpm/fpm/fpm_conf.c`].
- `IO-HOOK.md` ("What does not use it") lists `socket_select` among the calls that
  block. The code sends it to the handler (`ext/sockets/sockets.c`, line 805) and
  `BLOCKING-IO.md` marks it poll. This page follows the code.

## Not known

1. A hooked call made from inside a userland `Fiber` that the request created:
   the scheduler switches from whatever fiber is current back to its loop
   (`php_scheduler_io_wait()` switches from `EG(current_fiber_context)`).
   Checked on 2026-12-13: 4 requests, each waiting 300 ms inside a `Fiber`, a
   `Fiber` in a `Fiber`, and a `Fiber` that suspends itself after its wait, all
   overlapped (`worker-async-userland-fiber.phpt`, `ECOSYSTEM-COMPATIBILITY.md`).
   A `Fiber` parked in a hooked call cannot be resumed by another request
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
4. TLS, ftp, curl, pgsql and mysqli query waits: documented, no test on this branch
   (see the table). Whether the tests on `topic/io-pgsql` fully cover pgsql after
   merging was not checked here [unknown].
5. Cold regular-file reads on a helper thread, and their ordering against other
   jobs in the pool [no test].
6. Windows, and the kqueue, event-port and WSAPoll poll backends [unknown].

## How to check a call yourself

Run it in two overlapping requests and compare wall time: the total should be
close to one request, not two. The tests above do this with
`sapi/fpm/tests/worker-io.inc` (`worker_io_overlap()` and
`worker_io_served_meanwhile()`); copy one of them for a call that is not listed.
