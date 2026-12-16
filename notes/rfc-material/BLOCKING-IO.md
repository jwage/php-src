> **Status 2026-12-14.** Rewritten for the IO layer on the API of php/php-src pull request 23997 (a provider parks the wait). The mechanisms below are what the code does at the tips named in `SUSPENSION-POINTS.md`. Behaviour was not re-measured on the rebuilt stack; measurements in this page (the ext-parallel section) are from the earlier layout and say so.

In async mode a request gives way to the others when it waits. A wait that does not go through
the scheduler's IO provider blocks the whole thread (the child, without `worker.threads`) until
it ends. See `IO-HOOK.md` for the API and `SUSPENSION-POINTS.md` for the test-backed list.

Mechanisms:

- **poll**: the wait is an operation of the provider (a Poll, Timer, Any, WaitPid or SigWait, or a
  data operation that found it would block); the scheduler parks the request on its descriptors
  with the other requests'.
- **thread**: the call runs on a helper thread (`php_offload_run()`, `php_offload_run_copy()`; at
  most `worker.max_helper_threads` threads, 4 by default, started on first use inside the child)
  while the request is parked. Only where `php_io_can_yield()`.
- **poll with a pause**: `php_flock_yielding()` and `php_waitpid_yielding()` try without
  blocking and wait with a Timer operation between tries; no helper thread.
- **blocks**: nothing hooks it; every request of the thread waits.

A wait that happens where the request cannot be parked (no scheduler on the thread, no request slot,
`zend_fiber_switch_blocked()`) is the core's own blocking wait, whatever its row says.

| Call | How | Notes |
|---|---|---|
| Reading the request, writing the response (FastCGI) | poll | `main/fastcgi.c` waits with `php_io_poll()`. Header read, body read and response writes yield; a client that stops reading or sending holds only its own request. |
| TCP/UDP/UNIX stream sockets: `fsockopen`, `stream_socket_client`, `file_get_contents('http://...')`, `fread` on sockets, SOAP, mysqli/mysqlnd, redis clients that use streams | poll | Connect (`php_network_connect_socket()`), accept, read and write wait through `php_pollfd_for_io()` (a Poll operation). A blocking `send()` on a provider path is `MSG_DONTWAIT` plus a wait for room. Tested over plain TCP and UNIX sockets (`worker-io-socket.phpt`). |
| TLS (`ssl://`, `tls://`, `https://`) | poll | Handshake and data waits in `ext/openssl/xp_ssl.c` go through `php_pollfd_for_io()`, with every wait result checked. Test: `ext/openssl/tests/io_hooks_tls_waits.phpt` (with a test provider); no `worker-*.phpt` runs a TLS handshake. |
| `curl_exec`, `curl_multi_exec` + `curl_multi_select` | poll | Under a provider `curl_exec()` runs `curl_multi_socket_action()` and waits with one Any operation; `curl_multi_select()` waits with an Any of its descriptors (`ext/curl/multi.c`). Without a provider `curl_exec()` is `curl_easy_perform()`. Tests: `ext/curl/tests/curl_exec_io_provider*.phpt`; no `worker-*.phpt` runs curl outside a parallel thread. |
| `ftp_*` | poll | `ext/ftp/ftp.c` waits with `php_io_poll()`. Test: `ext/ftp/tests/ftp_io_provider.phpt`. Over TLS compile-checked only. |
| `pg_*`, `PDO_PGSQL` | poll, helper thread | Where `php_io_can_yield()`: libpq's non-blocking interface; sends, results, COPY, large objects (the server's `lo_*` called with a query, as libpq's use the blocking `PQfn`), prepared statement close, client encoding, `pg_socket_poll`, cancel, reset and connect wait for the socket with `php_io_poll()` / `php_io_sleep()`. The host name lookup, user name lookup and file reads inside libpq's connect, reset and (before libpq 17) cancel run on a helper thread, which holds a thread only for that call. `connect_timeout` applies (with `host=a,b` one deadline covers all hosts). Persistent connections are not shared. A request cut off in the middle of a command closes its connection without waiting for the server (`worker-io-pg-abort.phpt`). `pg_set_client_encoding('auto')` yields when the locale's character set is one PostgreSQL knows by that name; otherwise it blocks for one round trip. Tests: `ext/pgsql/tests/io_wait_*.phpt`, `ext/pdo_pgsql/tests/io_wait_*.phpt`, `worker-io-pg-*.phpt`. |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | poll | A Timer operation (`php_io_sleep()`); a provider that returns early is waited out until the deadline. |
| `stream_select`, `socket_select`, `mysqli_poll()` | poll | `php_select_yielding()` (an Any of Poll members and a Timer) when a provider is installed. |
| `Io\Poll\Context::wait()` | poll (see note) | On `topic/fpm-worker` and above the backends wait on their descriptor through the provider when `php_io_can_yield()`, and a wait with nothing armed is a Timer (commit af7184f3f0; `ext/standard/tests/poll/poll_wait_scheduler.phpt`, `worker-io-io-poll.phpt`). `REVIEW-DEFERRED.md` (D5) and `UPGRADING.INTERNALS` say it does not yield; the code and these tests say it does. To be reconciled. kqueue, event-port and WSAPoll backends untested. |
| Host name lookups: `gethostbyname`, `gethostbynamel`, `gethostbyaddr`, connects by name, `socket_addrinfo_lookup` | thread | A GetAddrInfo / GetNameInfo operation (`php_io_getaddrinfo()`, `php_io_getnameinfo()`); the scheduler runs it on a helper thread with `php_offload_run()` while the request is parked, and a request torn down meanwhile waits for the lookup to finish (`php_offload_run()` waits for its thread). A numeric host is resolved at once and never reaches the provider. |
| `dns_get_record`, `dns_check_record`, `getmxrr` | thread | `res_search()` based; on `topic/fpm-worker` and above they run on a helper thread through `php_offload_run_copy()` where `php_io_can_yield()` (a private copy of the arguments, so a request that ends during a lookup does not wait). `UPGRADING.INTERNALS` of the branches still says they stay blocking. macOS `dns_search()` path compile-checked only. |
| Reading regular files | direct / thread | Linux: `preadv2(RWF_NOWAIT)`; a read whose data is cached is direct, otherwise it runs on a helper thread (`php_offload_run_copy()`); elsewhere direct. A file that refuses `RWF_NOWAIT` (NFS, FUSE, `O_DIRECT`) is read directly and can block that file only. Writes to regular files go directly. |
| Pipes, terminals, devices (`proc_open`, `popen`, `php://stdin`) | poll / thread | Reads wait with a Poll operation. A write to a blocking pipe or FIFO waits for the pipe (`php_pollfd_for_io()`) and writes pieces that fit, so a reader that stops holds only its own request. A write to a terminal, a device or a socket descriptor opened as a plain stream runs on a helper thread (`worker-io-pipe-write-pool.phpt`). |
| `copy()`, `stream_copy_to_stream()` | poll / direct | With a provider installed, a copy where either side is a socket or pipe goes through the streams' own reads and writes (`main/streams/streams.c`), so a slow socket or pipe yields. Between two plain files the optimized fd-level copy (`copy_file_range` and the like) is still used and can block on a cold file. |
| `readfile()`, `fpassthru()`, `file_get_contents()` with a mappable file | poll / direct | With a provider installed the file is not mapped (a cold page of a mapping would be read by the thread, and a truncation during a slow client's wait would raise SIGBUS); data is read in chunks through the stream. |
| `stream_socket_recvfrom()`, `stream_socket_sendto()`, `stream_socket_accept()`, `fwrite()` on a socket | poll | The same waits as `fread()` and `fwrite()` on the socket; `stream_socket_sendto()` still sends all of the data before it returns. |
| `socket_read`, `socket_write`, `socket_recv`, `socket_recvfrom`, `socket_recvmsg`, `socket_send`, `socket_sendto`, `socket_sendmsg`, `socket_accept`, `socket_connect` (ext/sockets, blocking sockets) | poll | A blocking socket's call is made without waiting (`MSG_DONTWAIT`) and the wait is a Poll, Recv, Connect or Timer operation. `SO_RCVTIMEO` and `SO_SNDTIMEO` become deadlines. A socket set non-blocking is polled by the application, as before. Tests: `ext/sockets/tests/socket_io_hooks_*.phpt`. |
| `flock`, session file locks | poll with a pause | `php_flock_yielding()`: tries without blocking and pauses (1 to 50 ms, growing) between tries; holds no helper thread, so any number of requests can wait for one lock. A failed or cancelled wait is a failed lock, never a blocking `flock()`. |
| `proc_close`; `exec`, `shell_exec`, `system`, `passthru`, backticks waiting for the child | poll | With a provider the command is started so that its process id is known (`php_spawn_shell_pipe()`), its output is read through the streams, and the wait for the child is a WaitPid operation (`php_io_waitpid()`). Without the spawn support (`PHP_EXEC_SPAWN` unset) the family uses `popen()` and the final `pclose()` holds a helper thread. Orphaned children go to a reaper (`php_waitpid_orphan()`). Tests: `exec_io_provider*.phpt`, `worker-io-helper-pool.phpt`. |
| `pclose` (`popen` handles) | thread | `pclose()` cannot be polled; it holds one of the helper threads while the command runs, other jobs queue behind (`worker.max_helper_threads`). |
| `mail()` | poll | `sendmail_path` is started like `exec`; the message is written with `php_io_write()` and the exit awaited with a WaitPid operation. Tests: `mail_io_provider*.phpt`, `worker-io-mail.phpt`. |
| Session files garbage collection (`session_gc`, the probabilistic GC at `session_start()`) | thread | The directory walk runs on a helper thread (`php_offload_run_copy()`), for an absolute `save_path`. |
| `pfsockopen`, `STREAM_CLIENT_PERSISTENT`, `PDO::ATTR_PERSISTENT`, `pg_pconnect` | policy | Where `php_io_can_yield()` they open a normal connection instead of sharing one. mysqli `p:` connections are not covered. |
| `include` / `require` of a file not yet compiled | blocks | opcache avoids it after the first request. |
| `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`, `bzopen`, `compress.bzip2://` | poll (stream source) / blocks | No IO change to `ext/zlib` or `ext/bz2` (zlib has only a request-state entry). A source that is a PHP stream (`compress.zlib://http://...`, a pipe handed to `bzopen()`) waits through the stream layer like any other stream; a plain file is read directly. Test: `worker-io-compress.phpt` (written for the earlier layout; not re-run on the rebuilt stack). |
| `parallel\Future::value()`, `parallel\Channel::recv()`, `parallel\Sync::wait()`, `parallel\Events::poll()` (blocking, without a blocker), closing or destroying a `parallel\Runtime` that still has a task (ext-parallel, ZTS) | blocks | pthread condition variables inside the extension. Poll with `$future->done()` and `usleep()` instead, give `Events` a blocker (`setBlocker()`) or use it non-blocking, see below. |
| ldap, snmp, odbc, oci8, imap, sqlite/pdo_sqlite on a slow disk, memcached, PECL clients that use their own sockets | blocks | The library does its own IO. Run these in a pool without `worker.concurrency`. |
| CPU-bound PHP (regex, json, sorting, image processing, crypto) | blocks | PHP does not preempt. |
| A request with an open session | poll / poll with a pause | Session id, `$_SESSION` and the save handler state belong to each request. Two requests with the same session id take turns on the session lock (retried with a pause, so other requests keep running). Handlers registered with `session_set_save_handler()` in a request are shared by all requests of the child: register them once, in the worker script before the loop. |

A wait that happens while fiber switching is blocked does not yield even when its call is listed
above as poll: inside a tick function (`register_tick_function()`), a `pcntl` signal handler or the
end of the fibers. The scheduler then answers the operation `UNSUPPORTED`, the core waits, and the
`wait_not_yielding` callback logs why, once per request, at DEBUG level. A wait inside a destructor
that the cycle collector runs is not known to be one of these cases: untested.

If you are not sure whether a call in your application yields, run it in two overlapping requests
and compare the time: the total should be close to one request, not two.

## Running blocking code in parallel threads

A call that cannot yield (a library with its own IO, a CPU-bound function, `ldap_*`,
`sqlite3`, `password_hash()`) can run in a thread of its own with
[ext-parallel](https://github.com/krakjoe/parallel) (`parallel\Runtime`; third party, not
bundled, ZTS builds only) while the request waits and the other requests of the
child keep running. FPM does not need to know about the extension. Tested here with
ext-parallel master (f8b0003, no patch needed to build on this tree), see
EXTENSION-STATUS.md.

```php
$runtime = new parallel\Runtime();
$future = $runtime->run(function (string $password) {
    return password_hash($password, PASSWORD_ARGON2ID);   // blocks its own thread only
}, [$password]);

while (!$future->done()) {
    usleep(1000);          // gives way to the other requests of this child
}
$hash = $future->value();  // the task is finished: returns at once
```

`usleep()` is a Timer operation of the IO provider (`php_io_sleep()`), so the request is set aside
for the pause. Measured on the earlier layout, not re-measured on the rebuilt stack (debug build, 8 to 64 requests waiting at the same time for a 500 ms
task in one child, CPU from `/proc/<pid>/stat` in 10 ms ticks, so rough): the
requests finish together in about 500 ms plus the pause. The poll adds on average
half the pause to the time the request notices that the task has ended, and costs
CPU for each request that waits:

| pause | latency added (avg, max) | child CPU per waiting request, 64 requests, over 0.5 s |
|---|---|---|
| 1 ms | 0.6 ms, 1.4 ms | 3.1 ms (1.7 ms more than not polling) |
| 2 ms | 1.0 ms, 2.5 ms | 2.5 ms (1.1 ms more) |
| 5 ms | 2.7 ms, 6.7 ms | 1.7 ms (0.3 ms more) |
| 10 ms | 5.1 ms, 9.9 ms | 1.4 ms (the cost of creating the runtime) |

Creating a runtime costs about 1.4 to 2.2 ms of CPU per request here and is in every
row. A request that polls every millisecond uses about 0.3 % of a core while it
waits. 1 to 5 ms is a good pause; use a longer or a growing pause for tasks that
take seconds. The pause is also the granularity of everything else the request does
while it waits.

What not to do and what to know:

- **`$future->value()`, `Channel::recv()` and `Sync::wait()` block the whole child**,
  not just the request: they are condition variables inside the extension, which the
  scheduler cannot see (a blocking `Events::poll()` spins in the thread the same way unless
  it has a blocker, see below). Three overlapping requests that each
  call `value()` on a 400 ms task take 1.2 s, not 0.4 s, and nothing else in the child
  runs meanwhile (test: `worker-parallel-blocking-wait.phpt`). Only call them when
  `done()` is true, or in a pool without `worker.concurrency`.
- **A `Runtime` that is destroyed with a task still running blocks the child until
  the task ends** (the destructor joins the thread). A request that returns without
  waiting for its futures holds up its peers for the rest of the task, and `kill()`
  does not interrupt a blocking system call. Wait for your futures, or keep the
  runtime for the life of the worker script.
- **How many runtimes.** A runtime is a thread with its own engine: indicatively 0.6
  to 0.9 MB, 5 ms to create and 1.2 ms for a task round trip in a debug build.
  Creating one per request is simple but costs that every time; keeping a few
  in a variable of the worker script (before the loop; each `worker.threads` thread
  boots its own) and sharing them is cheaper. Tasks on one runtime run one after
  the other, so a runtime serves as many concurrent blocking calls as there are
  threads in it: size the set for the blocking calls you expect at the same time,
  not for the requests, and leave the rest waiting on a queue of your own.
  Closing runtimes at the end of every request is the simplest and the wait is
  bounded by the task.
- **The thread is not a request.** Its engine is its own: output buffers, ini
  settings, `$_SESSION`, headers, error handlers, autoloaders and open files are
  not shared with the request, and nothing of the request's state is changed by
  it. It has no `$_SERVER` of the request and `getenv()` shows no FastCGI
  variables. What the thread prints (`echo`, warnings with `display_errors`) is not
  part of any response: it goes to the child's stderr, which `catch_workers_output`
  logs. Send results back through the future and log with `error_log()`.
- **Blocking calls inside the thread are plain blocking calls.** The thread has
  no scheduler and so no IO provider (the provider is per thread): `sleep`, `usleep`, `stream_select`, sockets, `flock`,
  `gethostbyname`, `curl_exec`, files, `pg_*`, `exec` and `proc_open` wait on
  the thread alone (`php_io_can_yield()` is false there), they do not use the helper threads, and they do not touch the
  request thread's fibers (tests: `worker-parallel-thread-io.phpt`,
  `worker-parallel-offload.phpt`).
- `exec`, `proc_open`, `popen` work in the request and in the thread while
  threads exist (`worker-parallel-fork.phpt`). A graceful reload, a stop and
  `pm.max_requests` let the tasks of the requests in flight finish; a runtime kept
  for the life of the script is closed when the script ends, which waits for its
  task (`worker-parallel-shutdown.phpt`).
- **`parallel\Events`.** In its blocking mode `poll()` is a loop, not a condition wait,
  and with nothing ready it calls the blocker if there is one and otherwise libc's
  `usleep(1)` now and then: so without a blocker it holds the thread (three requests
  that poll a 400 ms task take 1.2 s), and with
  `$events->setBlocker(function () { usleep(1000); return false; })` the `usleep()` is the
  yielding wait and they overlap (0.4 s). `setBlocking(false)` with your own `usleep()`
  loop does too, and `setTimeout()` ends a poll with `Events\Error\Timeout` as
  without a worker (test: `worker-parallel-events.phpt`).
- **`parallel\Sync`.** A runtime that waits on a `Sync` blocks only its own thread. A request
  that calls `wait()` holds the request thread until the notification (like `value()`);
  poll a value with `get()` and `usleep()` instead. The mutex of a `Sync` is recursive and
  owned by the thread, so a critical section (`$sync(function () { ... })`) in which the
  request yields (a `usleep()`, any hooked call) lets another request of the same thread
  into the section: the mutual exclusion is gone, silently (three requests that each add one
  to a shared `Sync` with a `usleep()` between the read and the write count one). Do not
  yield inside a critical section, or give each request its own `Sync` (test:
  `worker-parallel-sync.phpt`).
- **`max_execution_time` in the thread.** Every thread has its own execution timer, and the
  pool's value applies to the thread. A task that runs past it gets the fatal error in
  its thread and its future is `Killed`; the request that polls for it and the other
  requests do not notice. A request that waits in `Future::value()` is in a condition
  wait: the timer signal arrives and the wait goes on, so the request is stopped when
  the task ends, not on time (test: `worker-parallel-execution-time.phpt`).
- **The pool's `php_value`, `php_admin_value` and `disable_functions` hold in the thread**
  (`open_basedir`, `memory_limit`, locked `display_errors`, disabled functions): the thread gets
  them when its request starts (test: `worker-parallel-ini.phpt`).
- **`request_terminate_timeout`.** With `worker.concurrency` 1 the master ends the child when
  a request waits for a task past the limit, in `value()` or when polling, and replaces it
  (`worker-parallel-terminate.phpt`). With a higher concurrency the child ends the request
  itself and restarts the script, which destroys the runtime: the destructor joins the
  thread, so the child is held until the task ends. A task that has no end (and
  `max_execution_time = 0`) holds it for ever, and the master does not enforce the limit with
  a concurrency above 1, so the child stays in the pool and the connections it accepts
  are not answered. Give tasks a bound (`max_execution_time` applies in the thread, or
  watch the clock in the task and return); `worker-parallel-terminate-wedge.phpt` pins the
  hang (marked as expected to fail until the child ends itself).
- **pgsql and pdo_pgsql in the thread.** The list of persistent connections is per thread: a
  runtime never shares a connection with the request thread or another runtime, keeps
  its own for its next tasks and closes them when it is closed. A query in the thread
  blocks only the thread (test: `worker-parallel-pgsql.phpt`).
- Not tested: runtimes with a bootstrap file.
- ZTS only. In a pool without `worker.concurrency` there is nothing to give way to;
  `value()` is fine there.
