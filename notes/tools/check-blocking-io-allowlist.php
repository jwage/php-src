<?php
/*
 * NOTE 2026-12-14: written for the earlier IO hook design (php_io_wait(), a process wide handler,
 * classes named HOOKED). The IO layer is now the API of php-src PR 23997 (php_io_run(), a per-thread
 * provider; see BRANCHES.md and rfc-material/IO-HOOK.md). The scan patterns and the allow-list rows
 * name functions that no longer exist, so this script does not give a meaningful result on the
 * current branches until they are updated. It was not renamed or changed otherwise.
 *
 * The calls that check-blocking-io.php finds, and why each is all right.
 *
 * A row is [file, function, family, class, number of calls, reason]. File, function and
 * family are patterns where "*" matches anything; the first row that matches a site (one
 * function in one file, one family of calls) accounts for it, so specific rows come first.
 * The number is what the matching sites hold together; "*" where the rows stand for a
 * whole library or directory and a new call there would be the same kind of call.
 *
 *   HOOKED        waits through the IO wait hook (php_io_wait() and the helpers built on it)
 *   THREAD        runs on a helper thread (php_offload_run[_copy]())
 *   CANNOT BLOCK  cannot wait for anything outside the process
 *   LISTED        blocks, and sapi/fpm/docs/BLOCKING-IO.md says so
 *
 * Seeded from the blocking-IO audit (class counts in sapi/fpm/docs/IO-AUDIT.md) and
 * brought up to date for what has been fixed since. Functions starting with "#" are
 * macros. The code that only exists on Windows is not scanned: there is no hook there,
 * and every blocking call blocks.
 */

return [
    /* ---- the hook, the helper pool, the scheduler's own waits ---- */
    ['main/network.c', 'php_io_wait', 'poll', 'HOOKED', 1, 'the fallback when no handler is installed: a plain poll of one descriptor'],
    ['main/network.c', 'php_poll2', 'poll', 'HOOKED', 1, 'the select()-based poll() twin, the engine under php_pollfd_for*()'],
    ['main/php_network.h', '*php_poll2', 'poll', 'HOOKED', 1, 'the poll() mapping of php_poll2()'],
    ['main/php_network.h', 'php_pollfd_for_yielding', 'poll', 'HOOKED', 1, 'the yielding twin of php_pollfd_for(): hands the wait to the handler'],
    ['main/network.c', 'php_network_connect_socket', '*', 'HOOKED', 2, 'a non-blocking connect(), then php_pollfd_for_yielding()'],
    ['main/network.c', 'php_network_accept_incoming_ex', 'poll', 'HOOKED', 3, 'waits with php_pollfd_for_yielding() when a handler is set; php_pollfd_for() is the classic path and the zero wait right before accept()'],
    ['main/network.c', 'php_network_accept_incoming_ex', 'accept', 'CANNOT BLOCK', 1, 'called right after a zero-timeout poll said the listener is readable'],
    ['main/network.c', 'php_gai_run', 'lookup', 'THREAD', 1, 'getaddrinfo() on a helper thread (php_network_getaddrinfo)'],
    ['main/network.c', 'php_network_getaddrinfo', 'lookup', 'THREAD', 1, 'the numeric-host check (AI_NUMERICHOST: no lookup); the lookup is offloaded'],
    ['main/network.c', 'gethostname_re', 'lookup', 'THREAD', 3, 'gethostbyname_r() variants, run by php_ghbn_run on a helper thread'],
    ['main/network.c', 'php_network_gethostbyname', 'lookup', 'THREAD', 1, 'the plain gethostbyname() where there is no reentrant variant; otherwise offloaded'],
    ['main/network.c', 'php_network_getaddresses', 'lookup', 'THREAD', 1, 'the fallback when getaddrinfo() is missing, through php_network_gethostbyname()'],
    ['main/network.c', 'php_network_*', 'lookup', 'THREAD', 3, 'resolve through php_network_getaddresses(), which looks up on a helper thread'],
    ['main/offload.c', 'php_flock_yielding', 'lock', 'HOOKED', 2, 'a non-blocking flock() retried with pauses through the handler'],
    ['main/offload.c', 'php_waitpid_yielding', 'wait', 'HOOKED', 2, 'waitpid(WNOHANG) retried with pauses through the handler'],
    ['main/offload.c', 'php_offload_drain', '*', 'LISTED', 2, 'a request torn down while a job that works on its stack runs waits for the thread (jobs with a private copy are abandoned instead)'],
    ['main/offload.c', 'php_offload_wait', 'read', 'CANNOT BLOCK', 1, 'reads the notification byte after the handler said the pipe is readable'],
    ['main/offload.c', 'php_offload_thread', 'write', 'CANNOT BLOCK', 2, 'one byte into the notification pipe, which is empty'],
    ['main/offload.c', '*', 'lock', 'CANNOT BLOCK', 11, 'the pool lock and its condition variable: held for a few instructions, never across a call'],
    ['main/fastcgi.c', 'safe_read', 'read', 'HOOKED', 1, 'read after php_io_wait() said the socket is readable'],
    ['main/fastcgi.c', 'safe_write', '*', 'HOOKED', 3, 'send/write after php_io_wait() on EAGAIN'],
    ['main/fastcgi.c', 'fcgi_close', 'recv', 'CANNOT BLOCK', 1, 'MSG_DONTWAIT drain'],
    ['main/fastcgi.c', 'fcgi_accept_request', '*', 'CANNOT BLOCK', 3, 'the child waiting for its next connection: the idle wait of the scheduler, bounded by SO_RCVTIMEO; with async requests it is the only idle point'],
    ['main/fastcgi.c', 'fcgi_request_wait', 'poll', 'CANNOT BLOCK', 1, 'the idle wait of the scheduler'],
    ['main/fastcgi.c', 'fcgi_listen', '*', 'CANNOT BLOCK', 3, 'startup, before any request'],
    ['main/fastcgi.c', '#FCGI_LOCK', 'lock', 'CANNOT BLOCK', 1, 'the accept lock between children: held by the child that is idle, never by a request that runs'],
    ['main/flock_compat.c', 'php_flock', 'lock', 'LISTED', 1, 'the blocking flock() emulation (fcntl F_SETLKW) behind flock(); the yielding callers use php_flock_yielding()'],
    ['main/reentrancy.c', '#local_lock', 'lock', 'CANNOT BLOCK', 1, 'a lock around a libc call that is not reentrant, held for the duration of the call'],

    /* ---- streams ---- */
    ['main/streams/plain_wrapper.c', 'php_stdio_read_fd', 'read', 'HOOKED', 1, 'after php_io_wait() on a pipe, or after preadv2(RWF_NOWAIT), or on a helper thread'],
    ['main/streams/plain_wrapper.c', 'php_stdio_io_run', '*', 'THREAD', 2, 'the read/write of php_stdio_io_offloaded(), on a helper thread'],
    ['main/streams/plain_wrapper.c', 'php_stdio_write_fifo', '*', 'HOOKED', 4, 'a pipe is written when it is writable (poll of zero, then php_io_wait()), in pieces of PIPE_BUF that cannot block'],
    ['main/streams/plain_wrapper.c', 'php_stdio_pclose_run', 'process', 'THREAD', 1, 'pclose() on a helper thread'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_close', 'process', 'THREAD', 1, 'pclose() offloaded when a handler is set; the plain pclose() otherwise'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_close', 'fs', 'CANNOT BLOCK', 2, 'close() of a descriptor and unlink() of a temporary file'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_write', 'write', 'LISTED', 2, 'a regular file is written directly; terminals and devices run on a helper thread, the rest goes through php_stdio_write_fifo()'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_read', 'read', 'HOOKED', 2, 'the read after the wait of php_stdio_read_fd(); fread() is the FILE* variant for process pipes made by popen() (read ends of a pipe that was waited for)'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_set_option', 'lock', 'HOOKED', 1, 'flock() through php_flock_yielding()'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_set_option', 'map', 'LISTED', 2, 'mmap of a regular file (classic mode; not in async mode) and ftruncate'],
    ['main/streams/plain_wrapper.c', 'php_stdiop_sync', 'sync', 'LISTED', 2, 'fsync()/fdatasync() wait for the disk: listed with the file system calls'],
    ['main/streams/plain_wrapper.c', '*', 'fs', 'LISTED', 3, 'open(), readdir() and stdio calls on the file system: slow or network file systems block'],
    ['main/streams/xp_socket.c', 'php_sockop_read', 'recv', 'HOOKED', 1, 'MSG_DONTWAIT after php_pollfd_for_yielding()'],
    ['main/streams/xp_socket.c', 'php_sockop_write', '*', 'HOOKED', 2, 'send after php_pollfd_for_yielding(); with no timeout it waits first'],
    ['main/streams/xp_socket.c', 'php_sock_stream_wait_for_data', 'poll', 'HOOKED', 1, 'php_pollfd_for_yielding()'],
    ['main/streams/xp_socket.c', 'sock_recvfrom*', '*', 'HOOKED', 3, 'stream_socket_recvfrom(): waits through the hook, then reads what is there'],
    ['main/streams/xp_socket.c', 'sock_sendto*', '*', 'HOOKED', 5, 'stream_socket_sendto(): sends in pieces, waiting through the hook between them'],
    ['main/streams/xp_socket.c', 'php_sockop_set_option', '*', 'CANNOT BLOCK', 2, 'a zero-timeout poll and MSG_PEEK|MSG_DONTWAIT (the liveness check of a persistent connection)'],
    ['main/streams/xp_socket.c', 'php_sockop_flush', 'sync', 'CANNOT BLOCK', 1, 'fsync() of a socket descriptor fails at once with EINVAL: sockets do not sync'],
    ['main/io/php_io.c', 'php_io_generic_wait_for_data', 'poll', 'LISTED', 1, 'the generic copy loop (copy_file_range, sendfile, splice fallback) used by copy() and stream_copy_to_stream(); the streams path used with a handler goes through the streams own reads and writes'],
    ['main/io/*', '*', '*', 'LISTED', '*', 'php_io_copy(): kernel-side copy loops (copy_file_range, sendfile, splice). With a handler installed copy() and stream_copy_to_stream() copy through the streams instead, so a slow socket or pipe yields; the kernel loops are for classic mode'],
    ['main/main.c', 'php_error_cb', 'write', 'CANNOT BLOCK', 1, 'display_errors to stderr (the CLI); the FPM master drains the stderr of the child'],
    ['main/main.c', 'php_log_err_with_severity', 'write', 'CANNOT BLOCK', 1, 'error_log: an O_APPEND write to a local file'],
    ['main/main.c', 'php_execute_script_ex', 'fs', 'LISTED', 1, 'opens the primary script on the file system'],
    ['main/main.c', 'php_get_current_user', 'lookup', 'LISTED', 2, 'getpwuid(): an NSS lookup, once per request (get_current_user())'],
    ['main/main.c', 'sigchld_handler', 'wait', 'CANNOT BLOCK', 1, 'waitpid(WNOHANG) of a build with --enable-sigchild'],
    ['main/streams/streams.c', 'php_stream_free', 'fs', 'CANNOT BLOCK', 2, 'fclose() of a FILE* made by php_stream_cast(): closing does not wait'],
    ['main/fopen_wrappers.c', '*', '*', 'LISTED', '*', 'file system and ~user (NSS) lookups for paths'],
    ['main/php_scandir.c', '*', 'fs', 'LISTED', '*', 'directory read'],
    ['main/php_ini.c', '*', 'fs', 'CANNOT BLOCK', '*', 'reading php.ini at startup'],
    ['main/output.c', '*', 'write', 'CANNOT BLOCK', '*', 'stdout/stderr of the process: the FPM master drains the child pipe'],
    ['main/poll/poll_backend_epoll.c', 'epoll_backend_wait', 'poll', 'HOOKED', 2, 'the zero-wait fetch after the wait of the epoll descriptor through the hook'],
    ['main/poll/poll_backend_poll.c', 'poll_backend_wait', '*', 'HOOKED', 2, 'poll()/nanosleep() as the classic path; with a handler the wait goes through php_poll_yield_wait()'],
    ['main/poll/poll_backend_kqueue.c', '*', '*', 'HOOKED', '*', 'kevent() fetches events after the wait of the kqueue descriptor through the hook (not run on a BSD or macOS here); registration calls (add, modify, remove) do not wait'],
    ['main/poll/poll_backend_eventport.c', '*', '*', 'HOOKED', '*', 'port_getn() fetches events after the wait of the port descriptor through the hook (not run on illumos or Solaris here); the empty-set sleep goes through the hook'],

    /* ---- Zend ---- */
    ['Zend/zend_alloc.c', '*', 'map', 'CANNOT BLOCK', '*', 'anonymous memory'],
    ['Zend/zend_fibers.c', '*', 'map', 'CANNOT BLOCK', '*', 'anonymous memory for a fiber stack'],
    ['Zend/zend_call_stack.c', '*', '*', 'CANNOT BLOCK', '*', 'reads /proc/self/maps or the stack limits, once, at startup'],
    ['Zend/zend_perf_stat.h', '*', '*', 'CANNOT BLOCK', '*', 'a debugging aid that is not compiled in'],
    ['Zend/zend_vm_trace*', '*', '*', 'CANNOT BLOCK', '*', 'a debugging aid that is not compiled in'],
    ['Zend/zend_portability.h', '#DL_LOAD', 'map', 'CANNOT BLOCK', '*', 'dlopen() of an extension: at startup, or dl()'],
    ['Zend/zend_portability.h', '#zend_quiet_write', 'write', 'CANNOT BLOCK', 1, 'a write to the log or stderr, which the FPM master drains'],
    ['Zend/zend.c', 'zend_fopen_wrapper', 'fs', 'LISTED', 1, 'opens the primary script on the file system'],
    ['Zend/zend_stream.c', '*', '*', 'LISTED', '*', 'FILE*-based reads of the primary script (CLI/CGI); includes and requires read through php_stream_read() and yield'],
    ['Zend/zend_virtual_cwd.*', '*', 'fs', 'LISTED', '*', 'file system calls behind VCWD_*: slow or network file systems block'],
    ['Zend/zend_virtual_cwd.*', '*', 'process', 'LISTED', '*', 'VCWD_POPEN: see the process family'],
    ['Zend/Optimizer/zend_dump.c', '*', '*', 'CANNOT BLOCK', '*', 'debug output of the optimizer'],

    /* ---- sapi (not fpm): the handler is never installed there ---- */
    ['sapi/cli/*', '*', '*', 'CANNOT BLOCK', '*', 'the CLI and its built-in server do their own blocking IO: no handler is installed, there is one request at a time'],
    ['sapi/cgi/*', '*', '*', 'CANNOT BLOCK', '*', 'php-cgi does its own blocking IO: no handler is installed'],
    ['sapi/embed/*', '*', '*', 'CANNOT BLOCK', '*', 'embed does its own blocking IO: no handler is installed'],
    ['sapi/fuzzer/*', '*', '*', 'CANNOT BLOCK', '*', 'a test harness'],

    /* ---- ext/standard ---- */
    ['ext/standard/dns.c', 'php_gni_run', 'lookup', 'THREAD', 1, 'getnameinfo() on a helper thread (gethostbyaddr())'],
    ['ext/standard/dns.c', 'php_dns_search_run', 'lookup', 'THREAD', 1, 'dns_search() on a helper thread (macOS libinfo; not run here)'],
    ['ext/standard/dns.c', 'php_gethostbyaddr', 'lookup', 'LISTED', 1, 'gethostbyaddr() of the build without IPv6 (none that is built today): blocks; with IPv6 the reverse lookup runs on a helper thread (php_gni_run)'],
    ['ext/standard/dns.c', 'php_gethostbyname', 'lookup', 'THREAD', 1, 'php_network_gethostbyname(), looked up on a helper thread'],
    ['ext/standard/dns.c', 'gethostbynamel', 'lookup', 'THREAD', 1, 'php_network_gethostbyname(), looked up on a helper thread'],
    ['ext/standard/dns.c', 'dns_*', 'lookup', 'CANNOT BLOCK', 4, 'res_init() reads the local resolver configuration, dn_expand() parses a packet in memory; the search itself runs on a helper thread through PHP_DNS_SEARCH()'],
    ['ext/standard/dns.c', 'php_parserr', 'lookup', 'CANNOT BLOCK', 7, 'dn_expand() parses a packet that is already in memory'],
    ['ext/standard/php_dns.h', '#php_dns_search', 'lookup', 'THREAD', 3, 'the macro behind PHP_DNS_SEARCH(): res_nsearch/dns_search run on a helper thread, res_search (no reentrant variant) is the old fallback'],
    ['ext/standard/net.c', 'php_inet_ntop', 'lookup', 'CANNOT BLOCK', 1, 'getnameinfo() with NI_NUMERICHOST: formats an address'],
    ['ext/standard/exec.c', '*', 'process', 'THREAD', 2, 'popen() when no handler is installed, or the build has no posix_spawn_file_actions_addchdir(); the read side yields (stream), pclose() runs on a helper thread'],
    ['ext/standard/file.c', 'popen', 'process', 'THREAD', 1, 'popen(): the read side yields, pclose() runs on a helper thread'],
    ['ext/standard/proc_open.c', 'php_spawn_shell_pipe', 'process', 'CANNOT BLOCK', 1, 'posix_spawn() returns at once; the exit is waited for with php_waitpid_yielding()'],
    ['ext/standard/proc_open.c', 'proc_open', 'process', 'CANNOT BLOCK', 6, 'fork/posix_spawn/exec of the command: bounded (the child execs at once)'],
    ['ext/standard/proc_open.c', '*', 'fs', 'CANNOT BLOCK', 3, 'a pseudo terminal and /dev/null for the child'],
    ['ext/standard/mail.c', 'php_mail', 'process', 'THREAD', 3, 'popen() of sendmail where there is no posix_spawn path (or PHP_EXEC_NO_SPAWN): with a handler the message is written through the stream layer and pclose() runs on a helper thread; without one (classic mode) pclose() waits, one request at a time'],
    ['ext/standard/mail.c', 'php_mail_deliver_yielding', 'write', 'HOOKED', 1, 'a non-blocking write to the sendmail pipe, waiting through the hook when it is full'],
    ['ext/standard/mail.c', 'php_mail_pclose_run', 'process', 'THREAD', 1, 'pclose() of sendmail on a helper thread (the popen() path)'],
    ['ext/standard/streamsfuncs.c', '#php_select', 'poll', 'HOOKED', 1, 'stream_select() waits through the hook; select() is the classic path'],
    ['ext/standard/filestat.c', 'php_get_*_by_name', 'lookup', 'LISTED', 4, 'getpwnam()/getgrnam(): NSS lookups for chown()/chgrp() by name'],
    ['ext/standard/filestat.c', '*', 'fs', 'LISTED', '*', 'file system calls'],
    ['ext/standard/iptc.c', '*', '*', 'LISTED', '*', 'reads a file with stdio'],
    ['ext/standard/php_crypt_r.c', '*', 'lock', 'CANNOT BLOCK', '*', 'a lock around static state, held for one call'],
    ['ext/standard/string.c', 'localeconv_r', 'lock', 'CANNOT BLOCK', '*', 'a lock around localeconv(), held for one call'],

    /* ---- ext/sockets ---- */
    ['ext/sockets/sockets.c', 'php_sock_connect', 'connect', 'HOOKED', 3, 'a non-blocking connect(), then php_sock_wait()'],
    ['ext/sockets/sockets.c', 'php_accept_connect', 'accept', 'HOOKED', 2, 'accept after php_sock_wait() said the listener is readable'],
    ['ext/sockets/sockets.c', 'php_sock_select', 'poll', 'HOOKED', 1, 'socket_select() waits through the hook'],
    ['ext/sockets/sockets.c', '*', '*', 'HOOKED', '*', 'socket_read/recv/recvfrom/send/write/sendto: blocking sockets wait with php_sock_wait() first (honours SO_RCVTIMEO/SO_SNDTIMEO), non-blocking ones return at once'],
    ['ext/sockets/sendrecvmsg.c', 'get_ancillary_reg_entry', 'lock', 'CANNOT BLOCK', 1, 'a lock around the ancillary registry, held for one lookup'],
    ['ext/sockets/sendrecvmsg.c', '*', '*', 'HOOKED', 3, 'socket_sendmsg()/socket_recvmsg(): wait through the hook first'],
    ['ext/sockets/sockaddr_conv.c', 'php_sock_gai_run', 'lookup', 'THREAD', 1, 'getaddrinfo() on a helper thread'],
    ['ext/sockets/sockaddr_conv.c', 'php_sock_getaddrinfo', 'lookup', 'THREAD', 1, 'the inline getaddrinfo() of the case where no handler is installed or the name is numeric; with a handler the lookup runs on a helper thread (php_sock_gai_run)'],
    ['ext/sockets/sockaddr_conv.c', 'php_set_inet_addr', 'lookup', 'THREAD', 1, 'php_network_gethostbyname(), looked up on a helper thread'],

    /* ---- ext/session ---- */
    ['ext/session/mod_files.c', 'ps_files_open', 'lock', 'HOOKED', 1, 'php_flock_yielding()'],
    ['ext/session/mod_files.c', 'ps_files_walk_dir', 'fs', 'THREAD', 5, 'the walk of the garbage collection, on a helper thread'],
    ['ext/session/mod_files.c', 'ps_files_cleanup_dir', 'fs', 'LISTED', 2, 'the garbage collection walk when no handler is installed'],
    ['ext/session/mod_files.c', '*', '*', 'LISTED', '*', 'session files are read and written directly: local disk'],

    /* ---- ext/curl ---- */
    ['ext/curl/interface.c', 'curl_exec', 'curl', 'HOOKED', 1, 'curl_easy_perform() when no handler is installed; with one, the transfer runs on a temporary multi handle waited for through the hook'],
    ['ext/curl/interface.c', 'php_curl_perform_yielding', 'curl', 'HOOKED', 1, 'curl_multi_perform(): never waits, the wait is php_io_wait()'],
    ['ext/curl/interface.c', 'php_curl_multi_wait_yielding', 'curl', 'HOOKED', 2, 'curl_multi_waitfds() asks for the descriptors; the wait is php_io_wait()'],
    ['ext/curl/interface.c', '*', '*', 'CANNOT BLOCK', 3, 'CURLOPT_READFUNCTION/WRITEFUNCTION callbacks: read and write PHP streams that were opened for the transfer'],
    ['ext/curl/multi.c', 'curl_multi_exec', 'curl', 'CANNOT BLOCK', 1, 'curl_multi_perform() does not wait'],
    ['ext/curl/multi.c', 'curl_multi_select', 'curl', 'HOOKED', 1, 'curl_multi_wait() with a zero timeout when a handler is installed; the wait is php_io_wait()'],

    /* ---- ext/openssl ---- */
    ['ext/openssl/xp_ssl.c', 'php_openssl_sockop_io', '*', 'HOOKED', 6, 'SSL_read/SSL_write on a non-blocking socket, waiting through php_pollfd_for_yielding()'],
    ['ext/openssl/xp_ssl.c', 'php_openssl_enable_crypto', '*', 'HOOKED', 3, 'the handshake on a non-blocking socket, waiting through php_pollfd_for_yielding(); SSL_shutdown() sends close_notify only'],
    ['ext/openssl/xp_ssl.c', 'php_openssl_do_handshake', '*', 'HOOKED', 2, 'the handshake step; the caller waits through the hook'],
    ['ext/openssl/xp_ssl.c', 'php_openssl_handshake_*', '*', 'HOOKED', 2, 'the early-data handshake step; the caller waits through the hook'],
    ['ext/openssl/xp_ssl.c', 'php_openssl_sockop_close', 'tls', 'CANNOT BLOCK', 1, 'SSL_shutdown() on a non-blocking socket: sends close_notify only'],
    ['ext/openssl/xp_ssl.c', 'php_openssl_sockop_set_option', '*', 'CANNOT BLOCK', 3, 'the liveness check: a zero-timeout poll and MSG_PEEK|MSG_DONTWAIT'],
    ['ext/openssl/xp_ssl.c', '*', 'tls', 'LISTED', 3, 'reading the CA bundle and DH parameters from disk while an SSL context is made'],
    ['ext/openssl/*', '*', 'tls', 'CANNOT BLOCK', '*', 'PEM_read_bio_*()/BIO_*() work on memory buffers or small local files'],
    ['ext/phar/util.c', '*', 'tls', 'CANNOT BLOCK', '*', 'PEM_read_bio_*() of a key held in memory'],
    ['ext/mysqlnd/mysqlnd_auth.c', '*', 'tls', 'CANNOT BLOCK', 1, 'PEM_read_bio_PUBKEY() of the server key held in memory'],
    ['ext/mysqlnd/mysqlnd_connection.c', '*', 'poll', 'HOOKED', 1, 'mysqli_poll(): select() when no handler is installed, otherwise php_poll_yield_wait()'],

    /* ---- ext/ftp ---- */
    ['ext/mysqlnd/mysqlnd_ps.c', '*', 'sleep', 'CANNOT BLOCK', 1, 'inside #ifdef MYSQLND_DO_WIRE_CHECK_BEFORE_COMMAND, which is not defined'],
    ['ext/sockets/conversions.c', '*', 'fs', 'CANNOT BLOCK', 1, 'fstat() of a descriptor received over the socket: a local system call'],
    ['ext/ftp/ftp.c', 'my_accept', 'accept', 'HOOKED', 1, 'accept after my_poll() waited through the hook'],
    ['ext/ftp/ftp.c', 'my_recv_wrapper_with_restart', 'recv', 'HOOKED', 1, 'recv after my_poll() waited through the hook'],
    ['ext/ftp/ftp.c', 'my_send_wrapper_with_restart', 'send', 'HOOKED', 1, 'send after my_poll() waited through the hook'],
    ['ext/ftp/ftp.c', '*', 'tls', 'HOOKED', '*', 'SSL_* after my_poll() waited through the hook; SSL_shutdown() sends close_notify only'],

    /* ---- ext/pgsql, ext/pdo_pgsql (libpq) ---- */
    ['ext/pgsql/*', '*', '*', 'LISTED', '*', 'libpq calls that do their own IO outside the helpers (see the pgsql rows of BLOCKING-IO.md); the query paths wait through the hook'],
    ['ext/pdo_pgsql/*', '*', '*', 'LISTED', '*', 'libpq calls that do their own IO outside the helpers (see the pgsql rows of BLOCKING-IO.md); the query paths wait through the hook'],

    /* ---- libraries that do their own IO ---- */
    ['ext/pdo_mysql/*', '*', 'native', 'LISTED', '*', 'libmysqlclient builds do their own IO (the default mysqlnd waits through streams)'],
    ['ext/pdo_odbc/*', '*', 'native', 'LISTED', '*', 'ODBC drivers do their own IO'],
    ['ext/odbc/*', '*', '*', 'LISTED', '*', 'ODBC drivers do their own IO'],
    ['ext/pdo_sqlite/*', '*', 'native', 'LISTED', '*', 'SQLite reads and writes its file directly'],
    ['ext/sqlite3/*', '*', 'native', 'LISTED', '*', 'SQLite reads and writes its file directly'],
    ['ext/ldap/*', '*', '*', 'LISTED', '*', 'libldap does its own IO'],
    ['ext/snmp/*', '*', '*', 'LISTED', '*', 'net-snmp does its own IO'],
    ['ext/gd/*', '*', '*', 'CANNOT BLOCK', '*', 'image output through FILE* of a plain file or a memory buffer'],
    ['ext/dba/*', '*', '*', 'LISTED', '*', 'database files are read and written directly'],
    ['ext/mysqli/*', '*', 'native', 'LISTED', '*', 'libmysqlclient builds do their own IO (the default mysqlnd waits through streams)'],
    ['ext/zip/*', '*', 'fs', 'LISTED', '*', 'reads and writes archive files with stdio'],
    ['ext/xsl/*', '*', 'fs', 'LISTED', '*', 'a stylesheet file'],
    ['ext/dom/html_document.c', '*', 'accept', 'CANNOT BLOCK', 1, 'a callback parameter named accept, not accept(2)'],
    ['ext/pcre/php_pcre.c', '#php_pcre_mutex_lock', 'lock', 'CANNOT BLOCK', 1, 'the lock of the compiled-pattern cache, held for one lookup'],
    ['ext/shmop/*', '*', '*', 'CANNOT BLOCK', '*', 'shmat() maps a segment'],
    ['ext/ffi/*', '*', '*', 'LISTED', '*', 'native calls and library loading'],
    ['ext/readline/*', '*', '*', 'CANNOT BLOCK', '*', 'the interactive CLI shell'],

    /* ---- process, locks and kernel objects ---- */
    ['ext/pcntl/*', '*', '*', 'LISTED', '*', 'pcntl_wait*(), pcntl_sig*(), pcntl_fork/exec block (documented: pcntl is not for worker requests)'],
    ['ext/sysvmsg/*', '*', '*', 'LISTED', '*', 'msg_receive()/msg_send() block on the queue'],
    ['ext/sysvsem/*', '*', '*', 'LISTED', '*', 'sem_acquire() blocks on the semaphore'],
    ['ext/sysvshm/*', '*', '*', 'CANNOT BLOCK', '*', 'shmat() maps a segment'],
    ['ext/posix/*', '*', '*', 'LISTED', '*', 'NSS lookups of users and groups (the file/LDAP backends of the C library can block)'],
    ['ext/random/csprng.c', '*', '*', 'CANNOT BLOCK', '*', 'getrandom() or /dev/urandom: does not block once the kernel is seeded'],
    ['ext/soap/php_sdl.c', '*', '*', 'LISTED', '*', 'the WSDL cache is read and written directly: local disk'],
    ['ext/phar/*', '*', '*', 'LISTED', '*', 'phar archives are read and written with stdio and file system calls'],

    /* ---- opcache ---- */
    ['ext/opcache/*', '*', '*', 'LISTED', '*', 'shared memory, file cache and restart locks: local, and documented (the shared memory lock is held by one request at a time, the restart waits for readers)'],
];
