# What yields and what blocks (async worker mode)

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
| TCP/TLS/UDP/UNIX sockets through streams: `fsockopen`, `stream_socket_client`, `file_get_contents('http://...')`, `fread` on sockets, SOAP, mysqli/mysqlnd, redis clients that use streams | poll | Connect, TLS handshake, read, write. |
| `curl_exec`, `curl_multi_exec` + `curl_multi_select` | poll | Waits through `curl_multi_waitfds()` (libcurl 8.8+) or `fdset`. |
| `pg_*`, `PDO_PGSQL` | poll | Queries and connect; persistent connections are not shared between requests of a child in async worker mode. |
| `sleep`, `usleep`, `time_nanosleep`, `time_sleep_until` | poll | Waits again until the deadline when the handler returns early. |
| `stream_select` | poll | |
| Host name lookups: `gethostbyname`, `gethostbynamel`, `gethostbyaddr`, connects by name (IPv4 and IPv6), `socket_addrinfo_lookup`, `dns_get_record`, `dns_check_record`, `getmxrr` | thread | Numeric addresses are resolved at once. The jobs work on a private copy, so a request that ends during a lookup does not wait for it. On macOS `dns_get_record`, `dns_check_record` and `getmxrr` use `dns_search()` of libinfo on a helper thread (compile-checked only: untested). |
| Pipes, terminals, devices (`proc_open`, `popen`, `php://stdin`) | poll / thread | Reads wait with poll; writes run on a helper thread. |
| `flock`, session file locks | poll | Tries without blocking and pauses (1 to 50 ms) between tries; holds no helper thread, so any number of requests can wait for one lock. |
| `proc_close`; `exec`, `shell_exec`, `system`, `passthru`, backticks waiting for the child | poll | The command is started with `posix_spawn` (where the libc can set the working directory of the child), its output is read through the hook, and `waitpid` runs with `WNOHANG` and a pause between tries; no helper thread. Without that libc support the family uses `popen()`/`pclose()` (thread). |
| `pclose` (`popen` handles) | thread | `pclose()` cannot be polled. It holds one of the helper threads (`worker.max_helper_threads`, 4 by default) while the command runs; other jobs queue behind them without blocking the child. Where the libc cannot set the working directory of a spawned child (or a build with `-DPHP_EXEC_NO_SPAWN`, which forces this path and is tested), `exec`, `shell_exec`, `system`, `passthru` and `mail()` use `popen()`: their output is still read and written through the hook, but the final `pclose()` holds a helper thread too. |
| `mail()` | poll | `sendmail_path` is started like `exec`; the message is written through the hook and the exit is polled. |
| Session files garbage collection (`session_gc`, the probabilistic GC at `session_start()`) | thread | The directory walk runs on a helper thread. |
| `mysqli_poll()`, `Io\Poll\Context::wait()` (epoll, poll backends) | poll | The kqueue and event port backends wait through the hook too, but were only compile-checked (no BSD, macOS or illumos machine was available): untested. The WSAPoll backend and everything else on Windows have no hook and block. |
| `pfsockopen`, `STREAM_CLIENT_PERSISTENT` | poll | Persistent streams are not shared between requests of a child in async worker mode: the call opens a plain connection. mysqli persistent links come from a pool, one per request. |
| `include` / `require` of a file not yet compiled | blocks | opcache avoids it after the first request. |
| `socket_read`, `socket_write`, `socket_recv`, `socket_recvfrom`, `socket_recvmsg`, `socket_send`, `socket_sendto`, `socket_sendmsg`, `socket_accept`, `socket_connect`, `socket_select` (ext/sockets, blocking sockets) | poll | Honors SO_RCVTIMEO / SO_SNDTIMEO. A socket set non-blocking is polled by the application, as before. |
| ldap, snmp, odbc, oci8, imap, sqlite/pdo_sqlite on a slow disk, memcached, PECL clients that use their own sockets | blocks | The library does its own IO. Run these in a pool without `worker.concurrency`. |
| CPU-bound PHP (regex, json, sorting, image processing, crypto) | blocks | PHP does not preempt. |
| A request with an open session | poll / thread | Session id, `$_SESSION` and the save handler state belong to each request. Two requests with the same session id take turns on the session lock (the file handler's lock is retried with a pause, so other requests keep running). Handlers registered with `session_set_save_handler()` in a request are shared by all requests of the child: register them once, in the worker script before the loop. |

If you are not sure whether a call in your application yields, run it in two
overlapping requests and compare the time: the total should be close to one
request, not two.
