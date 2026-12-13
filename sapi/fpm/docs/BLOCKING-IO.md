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
| `stream_select` | poll | |
| Reading and writing files | thread / direct | A regular file is read directly when its data is in the page cache (Linux), on a helper thread otherwise; elsewhere read directly. Writes to regular files go directly. A descriptor whose filesystem or open mode does not take a non-blocking read (NFS, FUSE, `O_DIRECT`) is read directly and can block, for that file only. |
| `copy()`, `stream_copy_to_stream()`, `file_put_contents($file, $stream)` | poll / thread / direct | Copied through the streams' own reads and writes, so a slow socket or pipe at either end yields. Classic mode copies with `copy_file_range`, `sendfile` or `splice`; those calls would block the whole child, so async mode does not use them. |
| `readfile()`, `fpassthru()` | poll / thread / direct | Read in chunks like `fread()`. Classic mode maps the file; async mode does not, because a cold page of the mapping would block the child and a file truncated while a slow client reads it would make the output fail. |
| `stream_socket_recvfrom()`, `stream_socket_sendto()`, `stream_socket_accept()`, `fwrite()` on a socket without a timeout | poll | The same waits as `fread()` and `fwrite()` on the socket. `stream_socket_sendto()` still sends all of the data before it returns. |
| `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`, `bzopen`, `compress.bzip2://` | poll / direct | Opened for reading, a socket or pipe source (`compress.zlib://http://...`) is first read to the end through the stream layer into a temporary file; the library reads that file. For a plain file, and for writing, the library reads and writes the descriptor itself: a cold page or a slow target blocks the child. `bzopen('name')` is opened through the stream layer. |
| Pipes, terminals, devices (`proc_open`, `popen`, `php://stdin`) | poll / thread | Reads wait with poll. A write to a pipe or FIFO waits for the pipe with poll and writes pieces that fit (`PIPE_BUF`), so a reader that stops holds only its own request. A write to a terminal, a device or a socket descriptor opened as a plain stream still runs on a helper thread. |
| `flock`, session file locks | poll | Tries without blocking and pauses (1 to 50 ms) between tries; holds no helper thread, so any number of requests can wait for one lock. |
| `include` / `require` of a file not yet compiled | blocks | opcache avoids it after the first request. |
| ldap, snmp, odbc, oci8, imap, sqlite/pdo_sqlite on a slow disk, memcached, PECL clients that use their own sockets | blocks | The library does its own IO. Run these in a pool without `worker.concurrency`. |
| CPU-bound PHP (regex, json, sorting, image processing, crypto) | blocks | PHP does not preempt. |
| A request with an open session | poll / thread | Session id, `$_SESSION` and the save handler state belong to each request. Two requests with the same session id take turns on the session lock (the file handler's lock is retried with a pause, so other requests keep running). Handlers registered with `session_set_save_handler()` in a request are shared by all requests of the child: register them once, in the worker script before the loop. |

If you are not sure whether a call in your application yields, run it in two
overlapping requests and compare the time: the total should be close to one
request, not two.
