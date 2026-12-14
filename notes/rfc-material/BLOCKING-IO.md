# What yields and what blocks (async worker mode)

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

In async mode a request gives way to the others when it waits. A wait that
does not go through the scheduler blocks the whole child until it ends.

Mechanisms:

- **poll**: the wait is on a file descriptor, the scheduler polls it with the others.
- **thread**: the call runs on a helper thread (`php_offload_run()`, at most
  `worker.max_helper_threads` threads, 4 by default, started on first use inside the child) while the request is suspended.
- **blocks**: nothing hooks it; every request of the child waits.

| Call | How | Notes |
|---|---|---|
| Reading the request, writing the response (FastCGI) | poll | Header read, body read and response writes all yield; a client that stops reading or sending holds only its own request. |
| TCP/TLS/UDP/UNIX sockets through streams: `fsockopen`, `stream_socket_client`, `file_get_contents('http://...')`, `fread` on sockets, SOAP, mysqli/mysqlnd, redis clients that use streams | poll | Connect, TLS handshake, read, write. Tested over plain TCP; no `worker-*.phpt` runs a TLS handshake (`ssl://`, `https://`) or `ext/ftp`, so those paths are untested here. |
| `curl_exec`, `curl_multi_exec` + `curl_multi_select` | poll | Waits through `curl_multi_waitfds()` (libcurl 8.8+) or `fdset`. No `worker-*.phpt` runs curl outside a parallel thread: untested in async worker mode. |
| `pg_*`, `PDO_PGSQL` | poll, helper thread | Queries (also the sending of large ones), COPY, large objects (the server's `lo_*` functions called with a query, as libpq's use the blocking `PQfn`), prepared statement close, client encoding, `pg_socket_poll`, cancel, reset and connect poll the socket. The host name lookup, user name lookup and file reads inside libpq's connect, reset and (before libpq 17) cancel run on a helper thread, which holds a thread only for that call. `connect_timeout` applies. Persistent connections are not shared between requests of a child in async worker mode. `pg_set_client_encoding('auto')` yields like any other name when the locale's character set is one PostgreSQL knows by that name (`nl_langinfo(CODESET)`); for a system spelling only libpq's own table knows it blocks for its one round trip. A request that is cut off in the middle of a command (timeout, fatal error) closes its connection without waiting for the server to finish the command (`worker-io-pg-abort.phpt`); a persistent connection left busy or in a COPY is reset. |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | poll | Waits again until the deadline when the handler returns early. |
| `stream_select` | poll | |
| Host name lookups: `gethostbyname`, `gethostbynamel`, `gethostbyaddr`, connects by name (IPv4 and IPv6), `socket_addrinfo_lookup`, `dns_get_record`, `dns_check_record`, `getmxrr` | thread | Numeric addresses are resolved at once. The jobs work on a private copy, so a request that ends during a lookup does not wait for it. On macOS `dns_get_record`, `dns_check_record` and `getmxrr` use `dns_search()` of libinfo on a helper thread (compile-checked only: untested). |
| Reading and writing files | thread / direct | A regular file is read directly when its data is in the page cache (Linux), on a helper thread otherwise; elsewhere read directly. Writes to regular files go directly. A descriptor whose filesystem or open mode does not take a non-blocking read (NFS, FUSE, `O_DIRECT`) is read directly and can block, for that file only. |
| `copy()`, `stream_copy_to_stream()`, `file_put_contents($file, $stream)` | poll / thread / direct | Copied through the streams' own reads and writes, so a slow socket or pipe at either end yields. Classic mode copies with `copy_file_range`, `sendfile` or `splice`; those calls would block the whole child, so async mode does not use them. |
| `readfile()`, `fpassthru()` | poll / thread / direct | Read in chunks like `fread()`. Classic mode maps the file; async mode does not, because a cold page of the mapping would block the child and a file truncated while a slow client reads it would make the output fail. |
| `stream_socket_recvfrom()`, `stream_socket_sendto()`, `stream_socket_accept()`, `fwrite()` on a socket without a timeout | poll | The same waits as `fread()` and `fwrite()` on the socket. `stream_socket_sendto()` still sends all of the data before it returns. |
| `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`, `bzopen`, `compress.bzip2://` | poll / direct | Opened for reading, a socket or pipe source (`compress.zlib://http://...`) is first read to the end through the stream layer into a temporary file; the library reads that file. For a plain file, and for writing, the library reads and writes the descriptor itself: a cold page or a slow target blocks the child. `bzopen('name')` is opened through the stream layer. |
| Pipes, terminals, devices (`proc_open`, `popen`, `php://stdin`) | poll / thread | Reads wait with poll. A write to a pipe or FIFO waits for the pipe with poll and writes pieces that fit (`PIPE_BUF`), so a reader that stops holds only its own request. A write to a terminal, a device or a socket descriptor opened as a plain stream still runs on a helper thread. |
| `flock`, session file locks | poll | Tries without blocking and pauses (1 to 50 ms) between tries; holds no helper thread, so any number of requests can wait for one lock. |
| `proc_close`; `exec`, `shell_exec`, `system`, `passthru`, backticks waiting for the child | poll | The command is started with `posix_spawn` (where the libc can set the working directory of the child), its output is read through the hook, and `waitpid` runs with `WNOHANG` and a pause between tries; no helper thread. Without that libc support the family uses `popen()`/`pclose()` (thread). |
| `pclose` (`popen` handles) | thread | `pclose()` cannot be polled. It holds one of the helper threads (`worker.max_helper_threads`, 4 by default) while the command runs; other jobs queue behind them without blocking the child. Where the libc cannot set the working directory of a spawned child (or a build with `-DPHP_EXEC_NO_SPAWN`, which forces this path and is tested), `exec`, `shell_exec`, `system`, `passthru` and `mail()` use `popen()`: their output is still read and written through the hook, but the final `pclose()` holds a helper thread too. |
| `mail()` | poll | `sendmail_path` is started like `exec`; the message is written through the hook and the exit is polled. |
| Session files garbage collection (`session_gc`, the probabilistic GC at `session_start()`) | thread | The directory walk runs on a helper thread. |
| `mysqli_poll()`, `Io\Poll\Context::wait()` (epoll, poll backends) | poll | The kqueue and event port backends wait through the hook too, but were only compile-checked (no BSD, macOS or illumos machine was available): untested. The WSAPoll backend and everything else on Windows have no hook and block. |
| `pfsockopen`, `STREAM_CLIENT_PERSISTENT` | poll | Persistent streams are not shared between requests of a child in async worker mode: the call opens a plain connection. mysqli persistent links come from a pool, one per request. |
| `include` / `require` of a file not yet compiled | blocks | opcache avoids it after the first request. |
| `socket_read`, `socket_write`, `socket_recv`, `socket_recvfrom`, `socket_recvmsg`, `socket_send`, `socket_sendto`, `socket_sendmsg`, `socket_accept`, `socket_connect`, `socket_select` (ext/sockets, blocking sockets) | poll | Honors SO_RCVTIMEO / SO_SNDTIMEO. A socket set non-blocking is polled by the application, as before. |
| `parallel\Future::value()`, `parallel\Channel::recv()`, `parallel\Sync::wait()`, `parallel\Events::poll()` (blocking, without a blocker), closing or destroying a `parallel\Runtime` that still has a task (ext-parallel, ZTS) | blocks | pthread condition variables inside the extension. Poll with `$future->done()` and `usleep()` instead, give `Events` a blocker (`setBlocker()`) or use it non-blocking, see "Running blocking code in parallel threads". |
| ldap, snmp, odbc, oci8, imap, sqlite/pdo_sqlite on a slow disk, memcached, PECL clients that use their own sockets | blocks | The library does its own IO. Run these in a pool without `worker.concurrency`. |
| CPU-bound PHP (regex, json, sorting, image processing, crypto) | blocks | PHP does not preempt. |
| A request with an open session | poll / thread | Session id, `$_SESSION` and the save handler state belong to each request. Two requests with the same session id take turns on the session lock (the file handler's lock is retried with a pause, so other requests keep running). Handlers registered with `session_set_save_handler()` in a request are shared by all requests of the child: register them once, in the worker script before the loop. |

A wait that happens while fiber switching is blocked does not yield even when its call is listed
above as poll: inside a tick function (`register_tick_function()`), a `pcntl` signal handler or the
end of the fibers. The child then waits like a plain `poll()` and logs why, once per request, at
DEBUG level (`worker: a request waits without letting others run`). A wait inside a destructor that
the cycle collector runs is not known to be one of these cases: untested.

If you are not sure whether a call in your application yields, run it in two
overlapping requests and compare the time: the total should be close to one
request, not two.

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

`usleep()` goes through the IO wait hook, so the request is set aside for the
pause. Measured (debug build, 8 to 64 requests waiting at the same time for a 500 ms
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
  no scheduler: `sleep`, `usleep`, `stream_select`, sockets, `flock`,
  `gethostbyname`, `curl_exec`, files, `pg_*`, `exec` and `proc_open` wait on
  the thread alone, they do not use the helper threads, and they do not touch the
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
