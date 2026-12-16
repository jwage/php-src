# What a request has of its own (async worker mode)

When a request waits, the child saves the request's state and runs another one;
the state comes back when it resumes. This is what is separate per request.

Separate per request (saved when the request waits, restored when it resumes; a
new request starts from what the worker script set up before its loop):
`$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_SERVER`, `$_ENV` and the `php://input`
body (also with `REQUEST_BODY_FILE`); output buffers and headers; `ini_set()`
values (and what depends on them: the `mbstring.language` and `intl.default_locale`
settings); registered shutdown functions; error and exception handlers;
`error_get_last()`; autoloaders and `spl_autoload_extensions()`;
`mt_rand()`/`lcg_value()` sequences; the GMP random state; timezone and date
state; PCRE state (`preg_last_error()`); mbstring's internal and output
encoding, substitute character, detect order and input identification; the
last error of intl (`intl_get_error_code()`); stream wrappers and filters
registered with `stream_wrapper_register()` / `stream_filter_register()`, the
default stream context and the default `opendir()` handle; sessions; libxml and
SOAP state; the working directory (see below).

The working directory belongs to the process. A request that called `chdir()`
has its directory put back when it resumes and the child changes to the
script's directory when it is set aside, so relative paths keep meaning what the
request thinks. That costs two `chdir()` calls per switch, only for requests that
used `chdir()`. Code that relies on the directory but runs in a destructor or
from a thread of its own is not covered.

Shared by all requests of one child: functions, classes, interfaces and enums,
`define()`/`const` constants, static properties and static variables, objects held
by the worker script (a kernel, a container, a connection), `include_once`
tracking, `$GLOBALS` set by the worker script, open resources held by those.
Keep request data out of them.

State that belongs to the whole process is shared while requests overlap and is
reset when a request ends only if no other request is in flight: signals,
`nice`, user id, the locale (`setlocale()`), `umask`, `putenv`, `assert_options()`,
tick functions (`register_tick_function()`), the syslog identity. The options of
the multibyte regular expressions (`mb_regex_set_options()`, `mb_ereg_*`) are
shared too: they are put back (to what the script had after booting) when the
last request in flight ends, not before. The same holds for `snmp`, `phar`
(archives opened by a request), `pdo_dblib`, `sockets`' text buffer and tidy's
`clean_output`. Do not change these from a request in async mode. The scoreboard
(the FPM status page, `pm.status_path`) has one record per child: with several
requests in flight it shows the one that wrote last. The access log is not
affected, it uses each request's own address, URI, timing and status.

Limits: `memory_limit` is counted for the whole child; `max_execution_time`
is counted per scheduling slice of a request.

## Threads (`worker.threads`, ZTS builds)

Threads are a different split from fibers: each thread is a complete PHP
instance inside the child, and the engine already keeps its state per thread.

Separate per thread: everything the engine holds in thread-local storage under
ZTS: the executor and compiler globals (functions, classes, constants, statics,
objects, `$GLOBALS`), every module's globals (output, ini values, sessions,
`mt_rand()` state, PCRE, mbstring, the request globals), superglobals, the
request state registry (each thread has its own contexts), the booted
application (each thread runs `worker.script` and builds its own), the fiber
scheduler, `max_execution_time` (per-thread timers) and the working directory
(virtual, per thread: PHP's own file functions and `shell_exec()`, `exec()`, `popen()` follow it, `proc_open()` without `cwd` does not; the pool's `chdir =` is a real `chdir()` of the process that the virtual one only picks up when the script sets its own). The pool's `php_value`, `php_admin_value` and `disable_functions` are applied to each thread when it starts (to a thread an extension starts, such as an ext-parallel runtime, when its request starts). `static` variables and static properties are
per thread, so a counter kept in a static counts in one thread only. `$_ENV` is
filled per thread when its script boots.

Shared by all threads of a child: opcache (compiled scripts, one cache; a restart
waits for the readers of every thread), the loaded extensions and their
process-wide state, persistent connections of the process (extensions that keep
them per process, not per thread), open file descriptors (a file or socket opened in one thread is visible by
number to the others), the process real working directory, `umask`, the locale
(`setlocale()`) and the environment seen by child processes (`putenv()`), both of
which are not only shared but not memory safe under threads (C libraries read them
without a lock; do not call them), signals, `nice`, user id, `syslog`, and the memory of the process: a fatal error
that ends the process, or a segmentation fault, ends every thread. `memory_limit`
is per thread. An ordinary PHP fatal error (including out of memory and the
timeout) ends that thread's script only; the thread starts it again.

Sessions: session state and handlers are per thread; session files and other
stores are shared like any other external resource, so use the same locking as
across processes. Handlers registered by the worker script belong to that thread's
copy.

Fibers inside a thread (`worker.concurrency`) are isolated from each other as in the
section above; threads add the isolation of this section on top.

## The registry, entry by entry

Everything above is one registry in the code (`main/php_request_context.h`,
`php_request_state_register()`): core state and every module register in the same
table, and the table below is generated from it, so it lists what the code does
and nothing else. A row is `isolated` when it is switched with the request,
`shared` when it is one copy for the process on purpose, `reset` when it is only
put back when a request ends. `Scope` says whether a request's flows (contexts) would
share the state (`request`) or could own it separately (`context`); it is a
classification only, see `REQUEST-CONTEXT.md`, "Scope". Regenerate it with
`php -d extension=zend_test sapi/fpm/docs/isolation-table.php --update` in a build
with every extension loaded; `--check` compares it with the registry. The table
lists the extensions of the build it was made from (gmp, intl, soap, pgsql,
sockets, tidy, mysqli and opcache included); a module that is not loaded has no
row.

<!-- registry-table:begin -->
| Entry | Kind | Scope | End of request | What it holds |
|---|---|---|---|---|
| `core.sapi` | isolated | request | none | SAPI globals: request info, headers sent and to send, response code, the server context |
| `core.output` | isolated | context | none | output buffers and handlers, implicit flush, the position output started at |
| `core.ini` | isolated | context | none | ini_set() values, with what depends on them (mbstring.language, intl.default_locale, session.*) |
| `core.handlers` | isolated | context | reset hook | set_error_handler() and set_exception_handler(), and their stacks |
| `core.shutdown_functions` | isolated | request | none | register_shutdown_function() |
| `core.superglobals` | isolated | request | none | $_GET, $_POST, $_COOKIE, $_FILES, $_SERVER, $_REQUEST, $_SESSION, the php://input body |
| `core.request` | isolated | request | none | connection status, headers being sent, exit status |
| `core.last_error` | isolated | context | none | error_get_last() |
| `core.env` | shared | request | none | $_ENV: filled while the script boots, then shared |
| `core.statics` | shared | request | none | functions, classes, interfaces, enums, define()/const constants, static properties and variables, include_once tracking, objects held by the script |
| `core.persistent` | shared | request | none | persistent connections and other persistent resources |
| `streams` | isolated | request | reset hook | stream wrappers and filters registered with stream_wrapper_register() and stream_filter_register() |
| `date` | isolated | context | reset hook | the default timezone (date_default_timezone_set()), DateTime::getLastErrors() |
| `random` | isolated | context | reset hook | the mt_rand()/rand() and lcg_value() sequences |
| `openssl` | isolated | context | reset hook | the errors openssl_error_string() returns, and the mark that restores them after a call that is not the script's |
| `pcre` | isolated | context | none | preg_last_error(), preg_last_error_msg() |
| `zlib` | reset | request | reset hook | the client's Accept-Encoding and the compression handler it starts, put back when a request ends |
| `mbstring` | isolated | context | reset hook | internal and output encoding, the substitute character, the detect order, mb_http_input() |
| `mbstring.regex` | shared | context | reset hook | the options and the search position of mb_ereg*() and mb_regex_set_options(), put back when the last request in flight ends |
| `session` | isolated | request | reset hook | the session in progress, $_SESSION, handlers set with session_set_save_handler() |
| `filter` | isolated | request | reset hook | the raw input kept for filter_input() and filter_input_array() |
| `gettext` | shared | request | reset hook | the text domain (textdomain()), a process wide setting put back when the last request in flight ends |
| `gmp` | isolated | context | reset hook | the random state of gmp_random_bits(), gmp_random_range() and gmp_random_seed() |
| `intl` | isolated | context | reset hook | intl_get_error_code() and intl_get_error_message(); the default locale is an ini setting and travels with core.ini |
| `json` | isolated | context | reset hook | json_last_error(), json_last_error_msg() |
| `standard.ticks` | shared | request | reset hook | register_tick_function() |
| `standard.assert` | shared | context | reset hook | assert_options(), including the callback |
| `standard.syslog` | shared | request | reset hook | the syslog identity and options (openlog()) |
| `standard.script_info` | shared | request | reset hook | what getmyuid(), getmygid(), getmyinode() and getlastmod() cache about the script |
| `standard.environment` | shared | request | reset hook | the locale (setlocale()), umask(), putenv() and the system temporary directory |
| `standard.request` | isolated | request | reset hook | the default stream context, stream_filter_register() map, the default opendir() handle, the working directory (put back only for a request that used chdir()), strtok() position, http_get_last_response_headers(), the callback of usort() and the like and the state of a serialize() or unserialize() in progress |
| `libxml` | isolated | context | reset hook | libxml_use_internal_errors() and the collected errors, libxml_set_streams_context(), libxml_set_external_entity_loader() |
| `spl` | isolated | request | reset hook | autoloaders (spl_autoload_register()) and spl_autoload_extensions() |
| `odbc` | isolated | context | reset hook | odbc_error() and odbc_errormsg(), and the links odbc_connect() hands out again within a request |
| `opcache` | shared | request | reset hook | the compiled scripts, the file cache and its restarts; the per request lookup caches are set again when a request starts |
| `pdo_dblib` | shared | context | reset hook | the error record the FreeTDS callbacks fill before a connection has a handle to keep it, freed when the last request in flight ends |
| `pgsql` | isolated | request | reset hook | the default connection and the connections the request opened; at its end open transactions of persistent connections are rolled back |
| `phar` | shared | request | reset hook | the archives opened with phar:// or Phar, their aliases, Phar::interceptFileFuncs(), Phar::mungServer(), dropped when the last request in flight ends |
| `posix` | isolated | context | reset hook | posix_get_last_error() and posix_strerror(posix_get_last_error()) |
| `mysqli` | isolated | context | reset hook | mysqli_report() mode and the last connect error |
| `snmp` | shared | context | reset hook | the library's output and MIB options, the loaded MIBs and snmp_set_valueretrieval(), put back when the last request in flight ends |
| `soap` | isolated | context | none | what a SoapClient or SoapServer call keeps in the module globals while it runs |
| `sockets` | isolated | context | reset hook | socket_last_error() without a socket, and the error text buffer |
| `tidy` | shared | context | reset hook | the ob_tidyhandler flag (tidy.clean_output), a process wide setting put back when the last request in flight ends |
<!-- registry-table:end -->

## Frameworks: measured, Symfony 7

Overlapping requests in one process share the framework's services. A service
that holds "the current request" is wrong as soon as another request runs while
this one waits. Measured with `reactphp-experiment/WhoAmIController.php` (the
controller waits 20 ms on the database, then asks `RequestStack` which request
it is serving), 300 requests at once, in async worker mode (2 children x 64 requests at once) and on
a ReactPHP server using the IO hook:

| server | requests that saw their own request | saw another request |
|---|---:|---:|
| FPM async | 0 of 300 | 300 |
| ReactPHP with the IO hook | 0 of 300 | 300 |

So a Symfony application is not safe for overlapping requests as it is. Anything
that reads `RequestStack`, the security token, the locale or the router context
after a wait can see another user's request. The benchmark page is not affected
only because it reads nothing from the request after it waits. Frameworks need
per-request service state (a container scope per request) before async mode is
usable for them; until then run them in worker mode (`worker.concurrency = 1`)
and use async only for code that does not share request state, such as an API
written with that in mind.

### Workaround that needs no framework change: one kernel per request in flight

`reactphp-experiment/symfony-kernel-per-slot.php` keeps a pool of booted kernels
and gives each request its own for its whole life. With it, the 300-request check
above gives 300 of 300 requests seeing their own request, and throughput at 20 ms
of waiting is unchanged within noise (4843 vs 4678 requests/s, 2 children x 64
slots). Concurrency is bounded by the number of kernels, and anything a
kernel does not own (static properties, connections) is still shared.

### Wider probe: router, Doctrine and security token

`reactphp-experiment/IsolationProbe.php` (with `ProbeNote.php`) logs in a
different user for each request, makes it persist an entity, waits 20 ms on the
database, and then reads what it can see from shared services. 300 overlapping
requests in async worker mode, 2 children x 64 requests at once, with the Symfony security bundle
and its session enabled, each request sent with its own `Host` header:

| | request stack | router host | Doctrine: only its own entity pending | logged-in user |
|---|---:|---:|---:|---:|
| shared kernel | 18 of 300 | 18 of 300 | 0 of 300 | 18 of 300 |
| one kernel per request in flight | 300 of 300 | 300 of 300 | 300 of 300 | 300 of 300 |

With the shared kernel each request's unit of work held about 60 other requests'
pending entities, so a `flush()` by any request would have written the others'
data, and a request could see another request's logged-in user. Not covered:
logging context, and static properties in application or vendor code.

Running this probe also found two bugs in the session support, fixed since: a
request's user save handler (Symfony registers one on every request) was shared
with the others, and the boot-time handler state was recorded again after a
request ended with others in flight, which made later requests recurse into
their own handler. Both are covered by `worker-async-session-handler.phpt`
and by the 60-request check in the same file.

### What one kernel per request in flight costs

Measured on one child, release build, after the child was started: 1 request
against 64 requests at once, each held for the whole burst, so 64 kernels were
booted. `/bench?ms=300`: child memory 40.5 MB with one request, 46.6 MB with 64
(about 0.1 MB per extra kernel), the burst of 64 took 0.40 s against 0.30 s for
one (booting the extra kernels, about 1.5 ms each). `/probe` (router, Doctrine
entity manager, security token and session): 50.5 MB against 52.0 MB, 64 of 64
answered with 200, the burst took 0.12 s. The compiled container and opcache are
shared between kernels, and a kernel creates a service only when a request asks
for it, so an idle kernel is small. These are single runs of two routes of a small
application; an application with many large services will cost more per kernel.
