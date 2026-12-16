<?php
/*
 * NOTE 2026-12-14: written for the earlier IO hook design (php_io_wait(), a process wide handler,
 * classes named HOOKED). The IO layer is now the API of php-src PR 23997 (php_io_run(), a per-thread
 * provider; see BRANCHES.md and rfc-material/IO-HOOK.md). The scan patterns and the allow-list rows
 * name functions that no longer exist, so this script does not give a meaningful result on the
 * current branches until they are updated. It was not renamed or changed otherwise.
 *
 * Dev check, not a phpt: lists variables, in the C files that hold request or hook
 * state, that are not ZEND_TLS and not const: file-scope variables (static or not,
 * on one line or several), and function-local statics. Under ZTS such a variable is
 * shared by all threads: fine for process wide state (registries, pools, locks), a
 * bug for state of one request or one thread.
 *
 *   php sapi/fpm/tests/check-zts-statics.php            # from the source root
 *
 * Exit status 1 when a variable is neither ZEND_TLS nor in the allow list below.
 * The files are the ones that register request state (php_request_state_register()),
 * the hook, the context, the scheduler, the helper pool and every file of the FPM
 * SAPI. The allow list is keyed by "file:name"; a function-local static by
 * "file:function():name".
 */

$root = dirname(__DIR__, 3);

/* "file:name" => why one copy for the whole process is right */
$allowed = [
    'main/php_request_context.c:php_request_entries' => 'the registry: written at startup, read only afterwards',
    'main/php_request_context.c:php_request_entry_count' => 'the registry',
    'main/php_request_context.c:php_request_entry_capacity' => 'the registry',
    'main/php_request_context.c:php_request_state_bytes' => 'the registry',
    'main/php_request_context.c:php_request_idle_enter' => 'set once by the SAPI at startup',
    'main/php_request_context.c:php_request_idle_leave' => 'set once by the SAPI at startup',
    'main/network.c:php_io_wait_installer' => 'process wide handler, debug assertion',
    'main/network.c:php_io_wait_installed' => 'process wide handler, debug assertion',
    'main/network.c:php_io_wait_owner_name' => 'process wide, names the owner of the process wide handler; written by the claim, read atomically',
    'main/network.c:php_io_wait_can_yield_query' => 'process wide, set once, read and written atomically; answers per thread',
    'main/offload.c:offload_mutex' => 'the helper pool is process wide',
    'main/offload.c:offload_cond' => 'the helper pool is process wide',
    'main/offload.c:offload_head' => 'the helper pool is process wide',
    'main/offload.c:offload_threads' => 'the helper pool is process wide',
    'main/offload.c:offload_idle' => 'the helper pool is process wide',
    'main/offload.c:offload_pending' => 'the helper pool is process wide',
    'main/offload.c:offload_max' => 'the helper pool is process wide',
    'main/offload.c:offload_atfork_once' => 'the helper pool is process wide',
    'main/offload.c:offload_pipe_mutex' => 'the helper pool is process wide',
    'main/offload.c:offload_pipe_count' => 'the helper pool is process wide',
    'main/network.c:php_io_wait_handler' => 'process wide by contract, installed once before the threads start',
    'main/offload.c:offload_pipes' => 'the helper pool is process wide, guarded by offload_pipe_mutex',
    'ext/standard/basic_functions.c:basic_globals_id' => 'the module globals: ZTS uses the id, NTS the struct',
    'ext/standard/basic_functions.c:basic_globals' => 'the module globals: ZTS uses the id, NTS the struct',
    'ext/libxml/libxml.c:php_libxml_initialized' => 'process wide libxml initialisation, set at MINIT',
    'ext/libxml/libxml.c:php_libxml_per_request_initialization' => 'set at MINIT, read only afterwards',
    /* worker.threads: process wide state is written before the threads start, or guarded, or atomic */
    'sapi/fpm/fpm/fpm_worker.c:fpm_threads' => 'what the PHP threads of a child share: set before they start, an atomic and a lock',
    'sapi/fpm/fpm/fpm_request.c:fpm_request_pool' => 'sized before the threads start, then guarded by its lock',
    'sapi/fpm/fpm/fpm_log.c:fpm_log_stream' => 'one access log stream, written under fpm_log_lock when there are threads',
    'sapi/fpm/fpm/fpm_log.c:fpm_log_lock' => 'the lock of the access log stream',
    'sapi/fpm/fpm/fpm_log.c:fpm_log_format' => 'configuration, set before the children are forked',
    'sapi/fpm/fpm/fpm_log.c:fpm_log_fd' => 'configuration, set before the children are forked',
    'sapi/fpm/fpm/fpm_log.c:fpm_access_suppress_paths' => 'configuration, set before the children are forked',
    'main/fastcgi.c:fcgi_in_shutdown_flag' => 'one flag for the process: an atomic, set from a signal handler or by any thread',
    'main/fastcgi.c:fcgi_accept_mutex' => 'Windows only: one mutex for the process',
    'main/fastcgi.c:is_impersonate' => 'Windows only: set at startup',
    'main/fastcgi.c:fcgi_log' => 'the logger, set at startup',
    'main/fastcgi.c:fcgi_mgmt_vars' => 'management variables, filled before the children are forked',
    'main/fastcgi.c:is_initialized' => 'set at startup',
    'main/fastcgi.c:is_fastcgi' => 'set at startup',
    'main/fastcgi.c:allowed_clients' => 'listen.allowed_clients, set before the children are forked',
    'sapi/fpm/fpm/fpm_main.c:parent' => 'set once, after the fork, before any thread starts',
    'sapi/fpm/fpm/fpm_main.c:fpm_is_running' => 'set once at startup',
    'sapi/fpm/fpm/fpm_main.c:php_optarg' => 'command line parsing, before the fork',
    'sapi/fpm/fpm/fpm_main.c:php_optind' => 'command line parsing, before the fork',
    'sapi/fpm/fpm/fpm_main.c:php_cgi_globals_id' => 'the module globals: ZTS uses the id, NTS the struct',
    'sapi/fpm/fpm/fpm_main.c:php_cgi_globals' => 'the module globals: ZTS uses the id, NTS the struct',
    'sapi/fpm/fpm/fpm_php.c:limit_extensions' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_php.c:worker_script' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_php.c:worker_concurrency' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_php.c:worker_threads' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_php.c:worker_terminate_timeout' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_php.c:worker_blocking_warning' => 'pool configuration, set when the child starts, before the threads',
    'sapi/fpm/fpm/fpm_scoreboard.c:fpm_scoreboard' => 'points into shared memory, set when the child starts; the records are locked',
    'sapi/fpm/fpm/fpm_scoreboard.c:fpm_scoreboard_i' => 'set when the child starts',
    'sapi/fpm/fpm/fpm_scoreboard.c:fpm_scoreboard_tick' => 'set once at startup',
    'sapi/fpm/fpm/zlog.c:zlog_fd' => 'log settings, set before the children are forked',
    'sapi/fpm/fpm/zlog.c:zlog_fd_is_stderr' => 'log settings, set before the children are forked',
    'sapi/fpm/fpm/zlog.c:zlog_level' => 'log settings, set before the children are forked',
    'sapi/fpm/fpm/zlog.c:zlog_limit' => 'log settings, set before the children are forked',
    'sapi/fpm/fpm/zlog.c:zlog_buffering' => 'log settings, set before the children are forked',
    'sapi/fpm/fpm/zlog.c:launched' => 'set once at startup',
    /* the master process's own state: written and read by the master only, or configuration
     * the child only reads (a thread does not write it, nor does anything it calls) */
    'sapi/fpm/fpm/fpm.c:*' => 'fpm_globals: set up by the master and before the fork, read only afterwards',
    'sapi/fpm/fpm/fpm_children.c:*' => 'the master forks and buries children; no thread runs this',
    'sapi/fpm/fpm/fpm_cleanup.c:*' => 'the cleanup list, run by the process that owns it, not by a thread',
    'sapi/fpm/fpm/fpm_clock.c:*' => 'clock source, decided at startup',
    'sapi/fpm/fpm/fpm_conf.c:*' => 'configuration parsing, in the master before the fork',
    'sapi/fpm/fpm/fpm_env.c:*' => 'the process title, set before the fork',
    'sapi/fpm/fpm/fpm_events.c:*' => 'the master event loop',
    'sapi/fpm/fpm/fpm_process_ctl.c:*' => 'the master process control',
    'sapi/fpm/fpm/fpm_shm.c:*' => 'sizes of the shared memory, set in the master',
    'sapi/fpm/fpm/fpm_signals.c:*' => 'signal setup in the master and when the child starts, before any thread; the handlers use only a pipe and an atomic',
    'sapi/fpm/fpm/fpm_sockets.c:*' => 'the listening sockets, created by the master',
    'sapi/fpm/fpm/fpm_status.c:*' => 'status page settings, set before the fork and read only',
    'sapi/fpm/fpm/fpm_stdio.c:*' => 'the pipes of the child output, set up before the threads start; a pipe write is atomic',
    'sapi/fpm/fpm/fpm_systemd.c:*' => 'the master heartbeat',
    'sapi/fpm/fpm/fpm_trace_mach.c:*' => 'the tracer, of the master, on macOS',
    'sapi/fpm/fpm/fpm_trace_pread.c:*' => 'the tracer, of the master',
    'sapi/fpm/fpm/fpm_trace_ptrace.c:*' => 'the tracer, of the master',
    'sapi/fpm/fpm/fpm_unix.c:*' => 'the page size, set at startup',
    'sapi/fpm/fpm/fpm_worker_pool.c:*' => 'the pool list, built by the master',
    'sapi/fpm/fpm/zlog.c:external_logger' => 'set once at startup',
    'sapi/fpm/fpm/zlog.c:level_names' => 'a table of names, never written',
    'sapi/fpm/fpm/fpm_request.c:requests_stages' => 'a table of names, never written',
    'sapi/fpm/fpm/fpm_php.c:thread_ini' => 'the pool settings the threads apply, copied when the child starts, read only afterwards',
    'sapi/fpm/fpm/fpm_php.c:thread_ini_kept' => 'set once in the child, before any other thread exists, read only afterwards',
    'ext/openssl/openssl.c:ssl_stream_data_index' => 'the index of the stream data slot, obtained once at startup',
    'ext/phar/phar.c:phar_save_resolve_path' => 'the original handler, set at startup',
    'ext/phar/phar.c:phar_orig_compile_file' => 'the original handler, set at startup',
    'ext/phar/phar.c:cached_phars' => 'the manifests of phar.cache_list: persistent, built at startup, read only afterwards',
    'ext/phar/phar.c:cached_alias' => 'the aliases of phar.cache_list: persistent, built at startup, read only afterwards',
    'ext/posix/posix.c:limitlist' => 'a table of names, never written (the check does not see the const of its element type)',
    'ext/snmp/snmp.c:*' => 'net-snmp keeps its MIB state per process: the settings saved here are put back when the last request in flight ends; snmp is not for worker.threads (EXTENSION-STATUS.md)',
    'ext/zend_test/test.c:*' => 'the test extension: its helpers and counters are used by one thread of a test at a time',
    'sapi/fpm/fpm/fpm_php.c:thread_ini_count' => 'the pool settings the threads apply, copied when the child starts, read only afterwards',
    'sapi/fpm/fpm/fpm_main.c:php_php_import_environment_variables' => 'the original handler of $_ENV, set at startup',
    'sapi/fpm/fpm/fpm_main.c:__riscosify_control' => 'a RISC OS build setting, never written',
    'main/network.c:php_network_getaddresses():ipv6_borked' => 'an atomic cache of one probe whose answer is the same for every thread',
    'main/streams/streams.c:url_stream_wrappers_hash' => 'registered at startup, read only afterwards (a request has its own table)',
    'ext/date/php_date.c:php_date_global_timezone_db' => 'set at startup',
    'ext/date/php_date.c:php_date_global_timezone_db_enabled' => 'set at startup',
    'ext/mbstring/mbstring.c:mb_convert_kana_flags' => 'a table, never written',
    'ext/mbstring/mbstring.c:check_utf8_ptr' => 'chosen once by CPU detection at startup',
    'ext/mbstring/mbstring.c:qprint_map' => 'a table, never written',
    'ext/pcre/php_pcre.c:php_pcre_version' => 'set at startup',
    'ext/pgsql/pgsql.c:pgsql_libpq_version' => 'set at startup',
    'ext/session/session.c:php_session_rfc1867_orig_callback' => 'set at startup',
    'ext/session/session.c:ps_modules' => 'the registered save handlers, written at startup',
    'ext/soap/soap.c:soap_lang_en' => 'set at startup',
    'ext/soap/soap.c:old_error_handler' => 'set at startup',
    'ext/soap/soap.c:php_soap_defEnc' => 'the encoding tables, built at startup',
];


$files = ['main/php_request_context.c', 'main/php_scheduler.c', 'main/php_worker.c', 'main/php_request_lifecycle.c',
    'main/offload.c', 'main/network.c', 'main/fastcgi.c', 'main/streams/streams.c'];
foreach (glob($root . '/sapi/fpm/fpm/*.c') as $path) {
    $files[] = 'sapi/fpm/fpm/' . basename($path);
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/ext', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'c' && str_contains(file_get_contents($file->getPathname()), 'php_request_state_register(')) {
        $files[] = substr($file->getPathname(), strlen($root) + 1);
    }
}
$files = array_filter(array_unique($files), fn ($f) => is_file($root . '/' . $f));
sort($files);

/* Replaces comments, string and character literals and preprocessor lines by blanks that keep the newlines. */
function strip_c(string $code): string
{
    $out = '';
    $length = strlen($code);
    $lineStart = true;
    for ($i = 0; $i < $length; $i++) {
        $c = $code[$i];
        $next = $code[$i + 1] ?? '';
        if ($c === '/' && $next === '*') {
            $end = strpos($code, '*/', $i + 2);
            $end = $end === false ? $length : $end + 2;
            $out .= preg_replace('/[^\n]/', ' ', substr($code, $i, $end - $i));
            $i = $end - 1;
        } elseif ($c === '/' && $next === '/') {
            $end = strpos($code, "\n", $i);
            $end = $end === false ? $length : $end;
            $out .= str_repeat(' ', $end - $i);
            $i = $end - 1;
        } elseif ($c === '"' || $c === "'") {
            $j = $i + 1;
            while ($j < $length && $code[$j] !== $c) {
                $j += $code[$j] === '\\' ? 2 : 1;
            }
            $out .= $c . str_repeat(' ', max(0, $j - $i - 1)) . $c;
            $i = $j;
        } elseif ($c === '#' && $lineStart) {
            $j = $i;
            while ($j < $length && ($code[$j] !== "\n" || $code[$j - 1] === '\\')) {
                $out .= $code[$j] === "\n" ? "\n" : ' ';
                $j++;
            }
            $i = $j - 1;
        } else {
            $out .= $c;
        }
        if ($c === "\n") {
            $lineStart = true;
        } elseif (!ctype_space($c)) {
            $lineStart = false;
        }
    }

    return $out;
}

/* Whether a declaration is not a variable of its own thread or is never written: thread local, or constant. */
function is_safe_declaration(string $decl): bool
{
    if (preg_match('/\b(ZEND_TLS|ZEND_EXT_TLS|_Thread_local|__thread)\b/', $decl)) {
        return true;
    }
    /* const after the last '*' (or no '*' at all) makes the variable itself read only */
    $head = preg_replace('/=.*$/s', '', $decl);
    $lastStar = strrpos($head, '*');
    $tail = $lastStar === false ? $head : substr($head, $lastStar);

    return (bool) preg_match('/\bconst\b/', $tail) || ($lastStar === false && preg_match('/\bconst\b/', $head));
}

/* Variables found in the code: [line, function or '', name, text] */
function declarations(string $code): array
{
    $found = [];
    $length = strlen($code);
    $depth = 0;
    $statement = '';
    $statementLine = 1;
    $line = 1;
    $function = '';
    /* what each open brace is: 'function', 'init' (an initializer or a type body) or 'block' */
    $stack = [];
    $paren = 0;

    $flush = function (string $text, int $at, string $function) use (&$found) {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return;
        }
        /* function local statics and file scope variables; not typedefs, prototypes, labels, returns */
        if ($function !== '') {
            if (!preg_match('/^static\b/', $text) || preg_match('/^static\s+(inline\b)/', $text)) {
                return;
            }
        } elseif (preg_match('/^(typedef|extern|return|goto)\b/', $text)) {
            return;
        }
        $head = preg_replace('/=.*$/s', '', $text);
        /* a prototype, or a function pointer parameter list: name followed by '(' */
        if (preg_match('/\w\s*\(/', $head) && !preg_match('/\(\s*\*\s*\w+\s*\)\s*\(/', $head)) {
            return;
        }
        /* struct, union or enum type definitions without a variable */
        if (preg_match('/^(static\s+)?(struct|union|enum)\s*\w*\s*\{[^}]*\}\s*$/', $text)) {
            return;
        }
        if ($function === '' && !preg_match('/\w/', $head)) {
            return;
        }
        /* the name: the last identifier of the declarator before '=' or '[' (the first of a list) */
        if (preg_match('/^((?:static\s+)?(?:struct|union|enum)\s*\w*\s*)\{/', $head, $m)) {
            /* a variable of an anonymous type: the declarator follows the closing brace */
            $close = strrpos($head, '}');
            $declarator = $close === false ? '' : substr($head, $close + 1);
            if (trim($declarator) === '') {
                return;
            }
        } else {
            $declarator = preg_replace('/\{.*$/s', '', $head);
        }
        $declarator = preg_replace('/\[[^\]]*\]/', '', $declarator);
        if (preg_match('/\(\s*\*\s*(\w+)\s*\)\s*\(/', $declarator, $m)) {
            $name = $m[1];
        } elseif (preg_match('/(\w+)\s*(,.*)?$/', trim($declarator), $m)) {
            $name = $m[1];
        } else {
            return;
        }
        if (in_array($name, ['void', 'int', 'char', 'long', 'static'], true)) {
            return;
        }
        $found[] = [$at, $function, $name, $text];
    };

    for ($i = 0; $i < $length; $i++) {
        $c = $code[$i];
        if ($c === "\n") {
            $line++;
        }
        if ($c === '(') {
            $paren++;
        } elseif ($c === ')') {
            $paren--;
        }
        if ($c === '{') {
            /* a function body follows ')' at file scope; an initializer follows '=' or the start of a type */
            $isFunction = $depth === 0 && preg_match('/\)\s*(__attribute__\s*\(\(.*?\)\)\s*)?$/s', $statement);
            if ($isFunction) {
                if (preg_match('/(\w+)\s*\([^()]*(\([^()]*\)[^()]*)*\)\s*(__attribute__\s*\(\(.*?\)\)\s*)?$/s', $statement, $m)) {
                    $function = $m[1];
                }
                $statement = '';
                $statementLine = $line;
                $stack[] = 'function';
            } elseif (end($stack) === 'function' || end($stack) === 'block') {
                /* a block inside a function; its statements start fresh */
                $stack[] = 'block';
                $statement = '';
                $statementLine = $line;
            } else {
                $stack[] = 'init';
                $statement .= '{';
            }
            $depth++;
            continue;
        }
        if ($c === '}') {
            $kind = array_pop($stack);
            $depth--;
            if ($kind === 'init') {
                $statement .= '}';
            } else {
                $statement = '';
                $statementLine = $line;
                if ($kind === 'function') {
                    $function = '';
                }
            }
            continue;
        }
        if ($c === ';' && $paren === 0 && end($stack) !== 'init') {
            $flush($statement, $statementLine, $function);
            $statement = '';
            $statementLine = $line;
            continue;
        }
        if ($statement === '' && ctype_space($c)) {
            $statementLine = $line + ($c === "\n" ? 1 : 0);
            continue;
        }
        $statement .= $c;
    }

    return $found;
}

$found = 0;
$used = [];
foreach ($files as $path) {
    $code = strip_c(file_get_contents($root . '/' . $path));
    /* a macro that stands for a declaration and ends without ';', e.g. ZEND_DECLARE_MODULE_GLOBALS(x) */
    $code = preg_replace('/^[ \t]*(ZEND_DECLARE_MODULE_GLOBALS|ZEND_EXTERN_MODULE_GLOBALS|ZEND_BEGIN_ARG\w*|ZEND_END_ARG_INFO)\([^;{}]*\)[ \t]*$/m', ';', $code);
    foreach (declarations($code) as [$number, $function, $name, $text]) {
        if (is_safe_declaration($text)) {
            continue;
        }
        /* written at MINIT only, read afterwards: class entries, handler tables, resource ids,
         * property tables, serializer and mutex registrations */
        if (preg_match('/\b(zend_class_entry|zend_object_handlers|xmlExternalEntityLoader|zif_handler|MUTEX_T|ps_serializer|zend_module_entry|sapi_module_struct|zend_multibyte_functions)\b/', $text)
            || preg_match('/^static\s+int\s+(le_\w+|my_module_number)\b/', $text)
            || preg_match('/^static\s+HashTable\s+\w*(properties|classes|exports)\b/', $text)) {
            continue;
        }
        $key = $function === '' ? "$path:$name" : "$path:$function():$name";
        if (isset($allowed[$key])) {
            $used[$key] = true;
            continue;
        }
        if (isset($allowed["$path:*"])) {
            $used["$path:*"] = true;
            continue;
        }
        $found++;
        echo "$path:$number: $name is not ZEND_TLS, not const and not allowed" . ($function === '' ? '' : " (static in $function())") . ": " . substr($text, 0, 100) . "\n";
    }
}

/* an allow list entry that matches nothing is a leftover: the file or the variable changed */
foreach ($allowed as $key => $reason) {
    $path = explode(':', $key)[0];
    if (!isset($used[$key]) && in_array($path, $files, true)) {
        echo "allow list entry without a variable: $key\n";
        $found++;
    }
}

echo $found ? "$found variable(s) to look at\n" : "ok: " . count($files) . " files\n";
exit($found ? 1 : 0);
