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
| `pg_*`, `PDO_PGSQL` | poll, helper thread | Queries (also the sending of large ones), COPY, large objects (the server's `lo_*` functions called with a query, as libpq's use the blocking `PQfn`), prepared statement close, client encoding, `pg_socket_poll`, cancel, reset and connect poll the socket. The host name lookup, user name lookup and file reads inside libpq's connect, reset and (before libpq 17) cancel run on a helper thread, which holds a thread only for that call. `connect_timeout` applies. Persistent connections are not shared between requests of a child in async worker mode. `pg_set_client_encoding('auto')` yields like any other name when the locale's character set is one PostgreSQL knows by that name (`nl_langinfo(CODESET)`); for a system spelling only libpq's own table knows it blocks for its one round trip. A request that is cut off in the middle of a command (timeout, fatal error) closes its connection without waiting for the server to finish the command (`worker-io-pg-abort.phpt`); a persistent connection left busy or in a COPY is reset. |
| `stream_select` | poll | |
| Pipes, terminals, devices (`proc_open`, `popen`, `php://stdin`) | poll / thread | Reads wait with poll; writes run on a helper thread. |
| `flock`, session file locks | poll | Tries without blocking and pauses (1 to 50 ms) between tries; holds no helper thread, so any number of requests can wait for one lock. |
| `include` / `require` of a file not yet compiled | blocks | opcache avoids it after the first request. |
| ldap, snmp, odbc, oci8, imap, sqlite/pdo_sqlite on a slow disk, memcached, PECL clients that use their own sockets | blocks | The library does its own IO. Run these in a pool without `worker.concurrency`. |
| CPU-bound PHP (regex, json, sorting, image processing, crypto) | blocks | PHP does not preempt. |
| A request with an open session | poll / thread | Session id, `$_SESSION` and the save handler state belong to each request. Two requests with the same session id take turns on the session lock (the file handler's lock is retried with a pause, so other requests keep running). Handlers registered with `session_set_save_handler()` in a request are shared by all requests of the child: register them once, in the worker script before the loop. |

If you are not sure whether a call in your application yields, run it in two
overlapping requests and compare the time: the total should be close to one
request, not two.
