# Extensions in worker mode and async worker mode

Result of reading each bundled extension for three things: state that outlives a request,
blocking IO that would hold a child in async worker mode, and state two overlapping requests would corrupt.
*Reviewed* means read, not exercised: only the extensions with a test named below have one.

Verification state, 2026-12-13 (integration tip c4758cff73 and the per-branch runs of the
topic branches): the suites of the extensions below ran with no failure beyond the four that
also fail on the base build (`Zend/tests/stack_limit/gh16041_002` without phpdbg,
`ext/zend_test` `system_id_reinitialization`, two `ext/mysqli` tests): standard, sockets,
session, zlib, curl, mbstring, pgsql, pdo_pgsql, mysqli, mysqlnd, openssl, bz2, ftp, pdo,
spl, pcre, date, json, intl, opcache, soap, gmp, filter, phar, posix, libxml, tidy, odbc,
gettext. `Zend/tests/fibers` passes 122 of 122 on NTS and ZTS. The worker tests passed with
`opcache.jit` set to tracing and to function (NTS debug; ZTS with JIT not run). ThreadSanitizer
over the worker tests shows races only in opcache statistics and interned strings, the JIT
profile counter, the lazy fiber page size (fixed) and the ext-parallel mutex (documented);
none in an extension row below. ASAN and UBSAN over the worker tests: no report. No status
below changed because of these runs. Still untested: loaded third-party extensions (xdebug,
New Relic, pcov, Swoole), macOS, BSD, Windows, ZTS ASAN, loaded JIT on ZTS. The
`worker-opcache-restart-siblings` flake (3 to 7 % under load) was not reproduced in three
full suite runs and is unexplained.

Status: **fixed** = changed on this branch; **ok** = nothing to change; **limit** = works, with the limit stated; **open** = known gap.

| Extension | Status | Blocking IO | Notes |
|---|---|---|---|
| bcmath | ok | none | bcscale/ini_set visible to interleaved requests |
| bz2 | fixed | read mode: sockets and pipes are read through streams into a temporary file, `bzopen('name')` opens through streams; a plain file is read by the library (a cold page blocks) and writes go to the descriptor directly | per stream; tested by worker-io-compress |
| calendar | ok | none | none |
| ctype | ok | none | depends on process locale |
| curl | fixed | curl_exec/multi yield via waitfds | handles per request; `curl_share_init()` shares belong to the object that made them, `curl_share_init_persistent()` shares live in the child's persistent list (per thread under ZTS) and are shared by all its requests on purpose; both are used only from the child's thread, so libcurl needs no lock callbacks (read, no test) |
| date | ok | none | isolated per request (request state entry) |
| dba | limit | native db4/gdbm/lmdb block; stream handlers yield | handle not shareable across requests |
| dom | ok | libxml via streams: yields | libxml error state isolated per request (registry entry `libxml`; worker-async-libxml.phpt) |
| enchant | ok | local file work, blocks briefly | per object |
| exif | ok | streams: yields | INI shared |
| ffi | limit | native calls block | process-wide (unsupported in worker mode ) |
| fileinfo | ok | streams then CPU | per object |
| filter | ok | none | reset only when alone |
| ftp | fixed | waits through the scheduler (connect, transfers, TLS handshake) | per connection |
| gd | ok | streams: yields | none |
| gettext | fixed | none (local catalogs read direct) | process-global textdomain shared while peers run |
| gmp | fixed | none | random state per request (state op, conformance case; built with libgmp, passes) |
| hash | ok | streams: yields | none |
| iconv | ok | none | INI shared across interleaved requests |
| intl | fixed | none (CPU) | error code per request (state op), global iterators reset at request end; the default locale is an ini setting, per request; ICU's own process default (`uloc_setDefault`) is not touched by PHP |
| json | ok | none | per-request |
| ldap | limit | every ldap_*_s call blocks the child | global TLS options leak |
| lexbor | ok | none | per object |
| libxml | fixed | external entities via streams yield (http); local files direct | `libxml_use_internal_errors()`, the collected error list, the streams context and the external entity loader are saved and restored across a yield (registry entry `libxml`); worker-async-libxml.phpt |
| mbstring | fixed | none | encodings, substitute character, detect order, input identification per request (state op, worker-async-state-overlap); mb_regex_set_options() and the mb_ereg_* encoding, syntax, options and cached patterns are shared but put back when the last request in flight ends (request_state_reset_mbregex) |
| mysqli | fixed | mysqlnd sockets via streams: poll; mysqli_poll() yields | persistent links come from a pool, one connection per overlapping request (worker-io-persistent); mysqli_report() mode and the last connect error are per request (state op, conformance case) |
| mysqlnd | ok | streams: yields | stats approximate; one connection must not be shared by two requests |
| odbc | limit | driver calls block the child | last error text and state, and the connection list, are per request (state op, conformance case; needs libodbc); driver calls still block |
| opcache | fixed | shm lock waits block (short) | scripts shared by design worker-opcache-restart-siblings (flaky 3-7%) |
| openssl | fixed | handshake/read/write yield | ssl ctx isolated per request; the OpenSSL error queue (openssl_error_string()) is per request (state op, conformance case) |
| parallel | limit | `Future::value()`, `Channel::recv()`, a `Runtime` destroyed with a task block the child; the task's own blocking calls block its thread only | not bundled (krakjoe/parallel, ZTS, tested with master f8b0003). Poll `Future::done()` with `usleep()` to wait without holding the child; output of a task goes to stderr. See BLOCKING-IO.md, "Running blocking code in parallel threads"; `worker-parallel-*.phpt` (skipped without `TEST_FPM_EXTENSION_DIR` holding parallel.so) |
| pcntl | limit | waitpid/sigwait/fork block or act on whole child | process-wide (do not use ) |
| pcre | ok | none | isolated per request (request state entry) |
| pdo | fixed | per driver | needs live DB test |
| pdo_dblib | limit | FreeTDS own sockets: blocks | the error globals are put back when the last request in flight ends (shared entry; built with FreeTDS, no server to test against) |
| pdo_firebird | limit | libfbclient own IO: blocks | per connection |
| pdo_mysql | ok | mysqlnd streams: yields (libmysqlclient build blocks) | one handle per request |
| pdo_odbc | limit | driver blocks | per handle |
| pdo_pgsql | fixed | poll | commands serialized per connection, transactions not; no test on this branch (the worker-io-pg-*.phpt tests are on topic/io-pgsql and fpm-worker) |
| pdo_sqlite | limit | file IO + busy timeout inside lib | per connection (short local queries only ) |
| pgsql | fixed | poll | as pdo_pgsql; no test on this branch (worker-io-pg-*.phpt, see topic/io-pgsql) |
| phar | limit | streams: yield | archives opened during a request are closed when the last request in flight ends (shared entry, request_state_reset_phar); while requests overlap they stay open: load phars at boot or use classic mode |
| posix | ok | non-blocking syscalls | posix_get_last_error() is per request (state op, conformance case) |
| random | fixed | none | isolated per request, worker-async-random |
| readline | limit | tty: blocks | process-wide not for FPM |
| reflection | ok | none | per object |
| session | fixed (limited) | file locks via thread; files GC walk on a thread; handlers user code | per-request state op (id, data, status); user save handlers set inside a request are shared; worker-async-session |
| shmop | ok | none | per object |
| simplexml | ok | libxml streams | via libxml |
| snmp | limit | net-snmp sockets: blocks | the value retrieval mode and library state are put back when the last request in flight ends (shared entry, request_state_reset_snmp); calls block |
| soap | fixed | HTTP through streams: yields | SoapClient/SoapServer globals are kept per request. No test yet |
| sockets | fixed | read, write, recv, recvfrom, recvmsg, send, sendto, sendmsg, accept, connect, select and IPv6 lookups yield on blocking sockets | socket_last_error() without a socket is per request (state op, conformance case) |
| sodium | ok | none; pwhash is CPU-bound | per object document pwhash blocks child |
| spl | fixed | none | autoloaders and `spl_autoload_extensions()` per request (state op) |
| sqlite3 | limit | file IO and busy timeout inside lib: blocks | write lock held across a yield can stall another request |
| standard | fixed | files/pipes/flock/waitpid/dns (incl. gethostbyaddr)/sleep/select/mail()/exec family/pfsockopen hooks | process-wide: locale/umask/putenv shared while peers run , worker-async-* |
| sysvmsg | limit | msgrcv/msgsnd block the child | process-owned object (use IPC_NOWAIT ) |
| sysvsem | limit | semop blocks the child | semaphore is per process: fiber A holds, B blocks child forever (deadlock) (not across yield points ) |
| sysvshm | ok | none | each call atomic in a child |
| tidy | fixed | parse_file uses streams: yields | the clean_output flag is a process wide setting put back when the last request in flight ends |
| tokenizer | ok | none | lexer state saved/restored, no yield inside |
| uri | ok | none | synchronous parse and errors; memory checked flat over 500000 parse/modify/serialize rounds (RSS constant) |
| xml | ok | none | per parser |
| xmlreader | ok | libxml IO via PHP streams: yields | libxml error state isolated per request (registry entry `libxml`; worker-async-libxml.phpt) |
| xmlwriter | ok | streams: `openUri()` goes through libxml's output-filename hook, which `ext/libxml` replaces with PHP streams (`php_libxml_output_buffer_create_filename`), so it yields (read, no test) | libxml error state isolated per request (registry entry `libxml`; worker-async-libxml.phpt) |
| xsl | limit | external loads via PHP streams | PHP callbacks may yield; libxml error state isolated per request (registry entry `libxml`; worker-async-libxml.phpt) |
| zip | limit | libzip open/close/add block; extractTo uses streams | per object |
| zlib | limit | `gzopen`, `gzfile`, `readgzfile`, `compress.zlib://`: sockets and pipes are read through streams into a temporary file first (covered by the stream copy change); a plain file is read by the library (a cold page blocks) and writes go to the descriptor directly | tested by worker-io-compress (compress.zlib://http://) |
