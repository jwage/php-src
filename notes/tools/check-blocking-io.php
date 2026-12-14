<?php
/*
 * NOTE 2026-12-14: written for the earlier IO hook design (php_io_wait(), a process wide handler,
 * classes named HOOKED). The IO layer is now the API of php-src PR 23997 (php_io_run(), a per-thread
 * provider; see BRANCHES.md and rfc-material/IO-HOOK.md). The scan patterns and the allow-list rows
 * name functions that no longer exist, so this script does not give a meaningful result on the
 * current branches until they are updated. It was not renamed or changed otherwise.
 *
 * Dev check, not a phpt: finds the calls that can block the calling thread (read, recv,
 * connect, accept, wait, flock, poll, sleep, name lookups, popen, library calls that do
 * their own IO, ...) in main/, Zend/, ext/* and sapi/ (not sapi/fpm), and compares them
 * with the list in check-blocking-io-allowlist.php. With requests that run side by side
 * in one child (worker mode) a call that blocks holds up all of them, so every call is
 * accounted for:
 *
 *   HOOKED        waits through the IO wait hook (php_io_wait() and the helpers built on it)
 *   THREAD        runs on a helper thread (php_offload_run[_copy]())
 *   CANNOT BLOCK  cannot wait for anything outside the process (local descriptor that
 *                 is known to be ready, non-blocking call, bounded work, startup)
 *   LISTED        blocks, and the documentation says so (BLOCKING-IO.md)
 *
 *   php sapi/fpm/tests/check-blocking-io.php            # from the source root
 *   php sapi/fpm/tests/check-blocking-io.php --counts   # sites and calls per class
 *   php sapi/fpm/tests/check-blocking-io.php --dump     # every site found, as list entries
 *
 * Exit status 1 when a call is not in the list (UNACCOUNTED), when an entry says a
 * different number of calls than the code has, or when an entry matches nothing (the
 * code it described is gone: a stale entry). A new call that blocks has to be hooked,
 * moved to a thread, or listed with a reason that says why it does not matter.
 *
 * What it looks at: C and C++ files, comments, strings and the code that only exists on
 * Windows (the hook is not installed there) left out; tests and vendored libraries are
 * not scanned. A site is one function (or macro) and one family of calls in one file.
 * It finds calls by name: a blocking call made through a macro, a function pointer or a
 * library function that blocks inside (PQconnectPoll, curl_easy_perform, ...) is only
 * seen where the name is in the families below, and those are the library calls listed.
 */

$root = dirname(__DIR__, 3);
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = rtrim(substr($arg, 7), '/'); /* to check another checkout with this script */
    }
}

/* family => names of the functions, or a regular expression for the names */
$families = [
    'read' => 'read|pread|readv|preadv|fread|fgets|fgetc|getc|getline|getdelim',
    'write' => 'write|pwrite|writev|pwritev|fwrite|fputs|fputc|putc',
    'recv' => 'recv|recvfrom|recvmsg|recvmmsg',
    'send' => 'send|sendto|sendmsg|sendmmsg|sendfile',
    'connect' => 'connect',
    'accept' => 'accept|accept4',
    'poll' => 'poll|select|pselect|ppoll|epoll_wait|epoll_pwait|epoll_pwait2|kevent|port_getn|port_get|php_pollfd_for|php_pollfd_for_ms|php_pollfd_for_yielding',
    'sleep' => 'sleep|usleep|nanosleep|clock_nanosleep|php_sleep',
    'wait' => 'waitpid|wait|wait3|wait4|waitid|sigtimedwait|sigwaitinfo|sigwait|sigsuspend|pause',
    'lock' => 'flock|lockf|php_flock_yielding|sem_wait|sem_timedwait|semop|semtimedop|msgrcv|msgsnd|shmat|pthread_mutex_lock|pthread_cond_wait|pthread_cond_timedwait|pthread_join|tsrm_mutex_lock',
    'lookup' => 'getaddrinfo|gethostbyname|gethostbyname_r|gethostbyaddr|getnameinfo|getpwnam|getpwnam_r|getpwuid|getpwuid_r|getgrnam|getgrnam_r|getgrgid|getgrgid_r|res_nquery|res_nsearch|res_query|res_search|res_init|dn_expand|getservbyname|getservbyport|getprotobyname|getprotobynumber|getlogin|getlogin_r|initgroups|getgrouplist|dns_search|php_network_getaddresses|php_network_gethostbyname',
    'process' => 'system|popen|pclose|fork|vfork|execv|execvp|execve|execl|execlp|execle|posix_spawn|posix_spawnp|wordexp|VCWD_POPEN',
    'sync' => 'fsync|fdatasync|sync|msync|sync_file_range|syncfs',
    'map' => 'mmap|dlopen|splice|copy_file_range|fallocate|posix_fallocate|ftruncate',
    'fs' => 'fopen|fclose|open|openat|creat|opendir|readdir|scandir|glob|stat|lstat|fstat|realpath|unlink|rename|mkdir|rmdir|chown|chmod|access',
    'tls' => 'SSL_read|SSL_write|SSL_connect|SSL_accept|SSL_do_handshake|SSL_shutdown|BIO_read|BIO_write|PEM_read_bio\w*|PEM_read\w*|X509_STORE_load\w*|SSL_CTX_load_verify\w*',
    'curl' => 'curl_easy_perform|curl_multi_perform|curl_multi_wait|curl_multi_poll|curl_multi_waitfds|curl_easy_recv|curl_easy_send',
    'libpq' => 'PQ(?!(?:status|errorMessage|resultStatus|clear|getvalue|getlength|nfields|ntuples|fname|ftype|fsize|fmod|fnumber|isnull|cmdTuples|cmdStatus|oidValue|oidStatus|escape\w*|freemem|freeCancel|serverVersion|protocolVersion|transactionStatus|parameterStatus|backendPID|socket|isBusy|setnonblocking|isnonblocking|consumeInput|notifies|connectionNeedsPassword|connectionUsedPassword|resultErrorField|resultErrorMessage|resultVerboseErrorMessage|libVersion|host|port|db|user|pass|options|tty|connectdbParams|conndefaults|conninfoParse|conninfoFree|setErrorVerbosity|setErrorContextVisibility|trace|untrace|sslInUse|sslAttribute|hostaddr|nparams|paramtype|binaryTuples|fformat|ftable|ftablecol|getisnull|getCancel|resultMemorySize|unescapeBytea|sendQuery\w*|sendPrepare|sendDescribe\w*|sendClose\w*|encryptPassword\w*|connectStart\w*)\b)\w+|lo_\w+',
    'native' => 'ldap_\w+|snmp_(?:synch_\w+|sess_\w+|open|read|pdu\w*)|SQL(?:Connect|DriverConnect|ExecDirect|Execute|Fetch|FetchScroll)|OCI\w+|imap_\w+|mail_open|sqlite3_(?:step|exec|open\w*)|mysql_(?:real_connect|query|real_query|store_result|use_result|ping)|xmlSecurity\w+',
];

$exclude = [
    '#/(tests|Tests|test)/#',
    '#^ext/opcache/jit/ir/#',
    '#^ext/(pcre/pcre2lib|gd/libgd|mbstring/libmbfl|date/lib|fileinfo/libmagic|bcmath/libbcmath|lexbor|uri/uriparser|zend_test|skeleton|ffi/tests)/#',
    '#^ext/hash/(sha3|xxhash|murmur|sha256_|sha512_|md5|sha1|gost|haval|snefru|whirlpool|tiger|crc32|adler32|fnv|joaat|ripemd|xxh3)#',
    '#^Zend/(zend_vm_execute|zend_vm_opcodes|zend_vm_handlers|zend_gdb|Zend\.m4)#',
    '#^Zend/asm/#', '#^Zend/zend_(weakrefs|strtod)#',
    '#^main/(minilua|streams/tests)#',
    '#^sapi/(fpm|phpdbg|litespeed|tests)/#',
    '#^win32/#', '#^ext/com_dotnet/#', '#_arginfo\.h$#', '#_decl\.h$#',
    '#(^|/)(win32|windows|dns_win32|\w*_win32)[\w.-]*\.(c|h|cpp)$#',
];

ini_set('pcre.backtrack_limit', '100000000');
$mode = in_array('--dump', $argv ?? [], true) ? 'dump' : (in_array('--counts', $argv ?? [], true) ? 'counts' : 'check');

/* Blanks comments and string/character literals; keeps newlines so that lines stay lines. */
function blank_c(string $code): string
{
    return preg_replace_callback(
        '~/\*(?:[^*]++|\*(?!/))*+\*/|//[^\n]*+|"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)++\'~s',
        static function (array $m): string {
            $t = $m[0];
            if ($t[0] === '"') {
                return '""' . preg_replace('/[^\n]/', '', substr($t, 1, -1));
            }
            if ($t[0] === "'") {
                return "' '";
            }

            return preg_replace('/[^\n]/', ' ', $t);
        },
        $code
    );
}

/* Whether a preprocessor condition holds only on Windows (so the branch has no hook) or, negated, everywhere else. */
function windows_condition(string $cond): ?bool
{
    $cond = trim($cond);
    if (preg_match('/^(?:defined\s*\(\s*)?(PHP_WIN32|ZEND_WIN32|_WIN32|WIN32|__MINGW32__|__CYGWIN__)\s*\)?$/', $cond)) {
        return true;
    }
    if (preg_match('/^!\s*(?:defined\s*\(\s*)?(PHP_WIN32|ZEND_WIN32|_WIN32|WIN32)\s*\)?$/', $cond)) {
        return false;
    }

    return null;
}

/* Drops the lines that are only compiled on Windows; turns #define bodies into pseudo functions. */
function preprocess(string $code): string
{
    $lines = explode("\n", $code);
    $out = [];
    /* each open #if: [skipping now, branch is the Windows one, parent was skipping] */
    $stack = [];
    $skip = false;
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = $lines[$i];
        if (preg_match('/^\s*#\s*(ifdef|ifndef|if|elif|else|endif|define)\b\s*(.*)$/', $line, $m)) {
            $kind = $m[1];
            $arg = $m[2];
            if ($kind === 'ifdef') {
                $cond = windows_condition($arg);
            } elseif ($kind === 'ifndef') {
                $w = windows_condition($arg);
                $cond = $w === null ? null : !$w;
            } elseif ($kind === 'if' || $kind === 'elif') {
                $cond = windows_condition($arg);
            } else {
                $cond = null;
            }
            if ($kind === 'ifdef' || $kind === 'ifndef' || $kind === 'if') {
                /* $cond true: the branch exists only on Windows */
                $stack[] = [$skip, $cond === true, $cond];
                $skip = $skip || $cond === true;
            } elseif ($kind === 'elif') {
                [$parent, , $orig] = $stack[count($stack) - 1] ?? [false, false, null];
                $stack[count($stack) - 1] = [$parent, $cond === true, $cond];
                $skip = $parent || $cond === true;
            } elseif ($kind === 'else') {
                [$parent, $wasWin, $orig] = $stack[count($stack) - 1] ?? [false, false, null];
                /* the else of a Windows-only condition is the non-Windows branch; of "not Windows", the Windows one */
                $isWin = $orig === false;
                $stack[count($stack) - 1] = [$parent, $isWin, $orig];
                $skip = $parent || $isWin;
            } elseif ($kind === 'endif') {
                [$parent] = array_pop($stack) ?? [false];
                $skip = $parent;
            }
            if ($kind === 'define' && !$skip) {
                /* the body of a macro, with its continuation lines, as a pseudo function */
                $text = $line;
                $extra = 0;
                while (str_ends_with(rtrim($lines[$i + $extra]), '\\') && isset($lines[$i + $extra + 1])) {
                    $extra++;
                    $text .= "\n" . $lines[$i + $extra];
                }
                if (preg_match('/^\s*#\s*define\s+(\w+)(\([^)]*\))?\s*(.*)$/s', $text, $d) && trim($d[3], " \t\\\n") !== '') {
                    $out[] = '{#MACRO ' . $d[1] . ' ' . str_replace(['{', '}', "\n", '\\'], ' ', $d[3]) . '}';
                    for ($k = 0; $k < $extra; $k++) {
                        $out[] = '';
                    }
                } else {
                    for ($k = 0; $k < $extra; $k++) {
                        $out[] = '';
                    }
                    $out[] = '';
                }
                $i += $extra;
                continue;
            }
            $out[] = '';
            continue;
        }
        if ($skip) {
            $out[] = '';
        } else {
            $out[] = $line;
        }
    }

    return implode("\n", $out);
}

/* Names of the macros that stand for a function definition: the argument is the name. */
const FUNCTION_MACROS = ['PHP_FUNCTION', 'ZEND_FUNCTION', 'PHP_NAMED_FUNCTION', 'ZEND_NAMED_FUNCTION', 'PHP_METHOD', 'ZEND_METHOD'];

/* [function name, start offset, end offset] of every function at file scope, and of the macros. */
function functions(string $code): array
{
    $found = [];
    $length = strlen($code);
    $depth = 0;
    $declStart = 0;
    $stack = [];
    $paren = 0;
    for ($i = 0; $i < $length; $i++) {
        $c = $code[$i];
        if ($c === '(') {
            $paren++;
        } elseif ($c === ')') {
            $paren = max(0, $paren - 1);
        } elseif ($c === '{') {
            if ($depth === 0) {
                $decl = substr($code, $declStart, $i - $declStart);
                $name = null;
                if (substr_compare($code, '#MACRO ', $i + 1, 7) === 0) {
                    preg_match('/\G#MACRO (\w+)/', $code, $m, 0, $i + 1);
                    $name = '#' . $m[1];
                } elseif (!preg_match('/=\s*$/', rtrim($decl)) && !preg_match('/^\s*(typedef|struct|union|enum)\b[^(]*$/', $decl)) {
                    $name = function_name($decl);
                }
                $stack[] = [$name, $i];
            } else {
                $stack[] = [null, $i];
            }
            $depth++;
            continue;
        } elseif ($c === '}') {
            if ($depth > 0) {
                [$name, $start] = array_pop($stack);
                $depth--;
                if ($depth === 0) {
                    if ($name !== null) {
                        $found[] = [$name, $start, $i];
                    }
                    $declStart = $i + 1;
                }
            }
            continue;
        } elseif (($c === ';' && $paren === 0 && $depth === 0)) {
            $declStart = $i + 1;
        }
    }

    return $found;
}

function function_name(string $decl): ?string
{
    $decl = trim($decl);
    if ($decl === '' || !preg_match('/\)\s*(__attribute__\s*\(\(.*?\)\)\s*)*$/s', $decl)) {
        /* K&R style or an attribute after the list: look for the first call-like name anyway */
        if (!preg_match('/\w\s*\(/', $decl)) {
            return null;
        }
    }
    if (!preg_match_all('/\b([A-Za-z_]\w*)\s*\(/', $decl, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        return null;
    }
    foreach ($all as $m) {
        $ident = $m[1][0];
        if (in_array($ident, ['__attribute__', 'ZEND_ATTRIBUTE_UNUSED', 'ZEND_ATTRIBUTE_FORMAT', 'ZEND_COLD', 'ZEND_NORETURN', 'defined', 'ZEND_ATTRIBUTE_DEPRECATED'], true)) {
            continue;
        }
        $after = substr($decl, $m[0][1] + strlen($m[0][0]) - 1);
        $depth = 0;
        $arg = '';
        for ($k = 0, $l = strlen($after); $k < $l; $k++) {
            if ($after[$k] === '(') {
                $depth++;
                if ($depth === 1) {
                    continue;
                }
            } elseif ($after[$k] === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $arg .= $after[$k];
        }
        $arg = trim(preg_replace('/\s+/', ' ', $arg));
        if (in_array($ident, FUNCTION_MACROS, true)) {
            return str_replace([', ', ','], '::', $arg);
        }
        if ($ident === strtoupper($ident) && strlen($ident) > 3 && str_contains($ident, '_') && preg_match('/^(PHP|ZEND|PHPAPI|ZEND_API|PDO|SAPI)_/', $ident)
            && !preg_match('/^(PHPAPI|ZEND_API|PHP_HASH_API|PHP_COMPILE|ZEND_COLD|ZEND_FASTCALL)$/', $ident)) {
            /* PHP_MINIT_FUNCTION(sockets), ZEND_INI_MH(OnUpdate...), PDO_... */
            return preg_replace('/^(PHP|ZEND)_/', '', $ident) . ($arg !== '' ? "($arg)" : '');
        }
        if (in_array($ident, ['PHPAPI', 'ZEND_API', 'PHP_HASH_API', 'ZEND_FASTCALL', 'ZEND_COLD', 'PHP_JSON_API'], true)) {
            continue;
        }

        return $ident;
    }

    return null;
}

/* The files to scan. */
$files = [];
foreach (['main', 'Zend', 'ext', 'sapi'] as $dir) {
    if (!is_dir("$root/$dir")) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!in_array($file->getExtension(), ['c', 'cpp', 're', 'h'], true)) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen($root) + 1);
        foreach ($exclude as $pattern) {
            if (preg_match($pattern, $rel)) {
                continue 2;
            }
        }
        $files[] = $rel;
    }
}
sort($files);

/* Every call found: [file, function, family, call, line] */
$calls = [];
$anchored = [];
foreach ($families as $family => $names) {
    $anchored[$family] = '~(?<![\w.>$])(' . $names . ')\s*\(~';
}
foreach ($files as $rel) {
    $text = file_get_contents("$root/$rel");
    if ($text === false || $text === '') {
        continue;
    }
    $code = preprocess(blank_c($text));
    $functions = functions($code);
    if (!$functions) {
        continue;
    }
    /* line numbers by offset */
    $lineOffsets = [0];
    for ($p = strpos($code, "\n"); $p !== false; $p = strpos($code, "\n", $p + 1)) {
        $lineOffsets[] = $p + 1;
    }
    foreach ($anchored as $family => $pattern) {
        if (!preg_match_all($pattern, $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($all as $m) {
            $offset = $m[0][1];
            $function = null;
            foreach ($functions as [$name, $start, $end]) {
                if ($offset > $start && $offset < $end) {
                    $function = $name;
                    break;
                }
            }
            if ($function === null) {
                continue; /* a prototype or a declaration, not a call */
            }
            $call = $m[1][0];
            /* fcntl(F_SETLKW) is the lock; the others are flags */
            $lo = 0;
            $hi = count($lineOffsets) - 1;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi + 1, 2);
                if ($lineOffsets[$mid] <= $offset) {
                    $lo = $mid;
                } else {
                    $hi = $mid - 1;
                }
            }
            $calls[] = [$rel, $function, $family, $call, $lo + 1];
        }
    }
    if (preg_match_all('~(?<![\w.>$])fcntl\s*\([^;]*?\b(F_SETLKW|F_OFD_SETLKW)\b~s', $code, $all, PREG_OFFSET_CAPTURE)) {
        foreach ($all[0] as $m) {
            $offset = $m[1];
            foreach ($functions as [$name, $start, $end]) {
                if ($offset > $start && $offset < $end) {
                    $lo = $offset === 0 ? 0 : substr_count($code, "\n", 0, $offset);
                    $calls[] = [$rel, $name, 'lock', 'fcntl(F_SETLKW)', $lo + 1];
                    break;
                }
            }
        }
    }
}

/* Sites: file + function + family */
$sites = [];
foreach ($calls as [$rel, $function, $family, $call, $line]) {
    $key = "$rel\0$function\0$family";
    $sites[$key]['calls'][] = [$call, $line];
    $sites[$key]['site'] = [$rel, $function, $family];
}
ksort($sites);

if ($mode === 'dump') {
    foreach ($sites as $s) {
        [$rel, $function, $family] = $s['site'];
        $names = array_count_values(array_column($s['calls'], 0));
        arsort($names);
        $what = implode(' ', array_map(fn ($n, $c) => $n . ($c > 1 ? "x$c" : ''), array_keys($names), $names))
            . ' @' . implode(',', array_column($s['calls'], 1));
        printf("%s\t%s\t%s\t%d\t%s\n", $rel, $function, $family, count($s['calls']), $what);
    }
    exit(0);
}

$list = require __DIR__ . '/check-blocking-io-allowlist.php';
$classes = ['HOOKED', 'THREAD', 'CANNOT BLOCK', 'LISTED'];
$problems = 0;

/* "*" matches any characters, also "/" */
$matcher = static function (string $glob): string {
    return '~^' . str_replace('\*', '.*', preg_quote($glob, '~')) . '$~';
};
foreach ($list as $n => $entry) {
    [$fileGlob, $functionGlob, $familyGlob, $class, $count, $reason] = $entry + [null, null, null, null, null, null];
    if (!in_array($class, $classes, true) || !is_string($reason) || trim($reason) === '' || !(is_int($count) || $count === '*')) {
        echo "allowlist entry #$n ($fileGlob $functionGlob $familyGlob): needs a class, a count (a number or '*') and a reason\n";
        $problems++;
        continue;
    }
    $list[$n] = [$matcher($fileGlob), $matcher($functionGlob), $matcher($familyGlob), $class, $count, $reason, "$fileGlob $functionGlob $familyGlob"];
}

/* The first entry that matches a site accounts for it. */
$perEntry = [];
$perClass = array_fill_keys($classes, [0, 0]);
$unaccounted = [];
foreach ($sites as $s) {
    [$rel, $function, $family] = $s['site'];
    $matched = null;
    foreach ($list as $n => $entry) {
        if ($entry[0] !== null && preg_match($entry[0], $rel) && preg_match($entry[1], $function) && preg_match($entry[2], $family)) {
            $matched = $n;
            break;
        }
    }
    if ($matched === null) {
        $unaccounted[] = $s;
        continue;
    }
    $perEntry[$matched]['sites'][] = $s;
    $perEntry[$matched]['calls'] = ($perEntry[$matched]['calls'] ?? 0) + count($s['calls']);
    $class = $list[$matched][3];
    $perClass[$class][0]++;
    $perClass[$class][1] += count($s['calls']);
}

foreach ($unaccounted as $s) {
    [$rel, $function, $family] = $s['site'];
    foreach ($s['calls'] as [$call, $line]) {
        echo "$rel:$line: $call() in $function() is not accounted for ($family)\n";
    }
    $problems++;
}
foreach ($list as $n => $entry) {
    if (!isset($perEntry[$n])) {
        echo "stale allowlist entry #$n: {$entry[6]} matches no call site\n";
        $problems++;
        continue;
    }
    if ($entry[4] !== '*' && $entry[4] !== $perEntry[$n]['calls']) {
        $where = [];
        foreach ($perEntry[$n]['sites'] as $s) {
            foreach ($s['calls'] as [$call, $line]) {
                $where[] = "{$s['site'][0]}:$line";
            }
        }
        echo "allowlist entry #$n ({$entry[6]}) says {$entry[4]} call(s), the code has {$perEntry[$n]['calls']}: " . implode(' ', array_slice($where, 0, 6)) . "\n";
        $problems++;
    }
}

if ($mode === 'counts') {
    $total = [0, 0];
    foreach ($perClass as $class => [$siteCount, $callCount]) {
        printf("%-13s %4d sites %5d calls\n", $class, $siteCount, $callCount);
        $total[0] += $siteCount;
        $total[1] += $callCount;
    }
    printf("%-13s %4d sites %5d calls (%d files scanned, %d allowlist entries)\n", 'TOTAL', $total[0], $total[1], count($files), count($list));
}

if ($problems) {
    echo "$problems problem(s)\n";
    exit(1);
}
echo 'ok: ' . count($sites) . ' sites, ' . count($calls) . ' calls in ' . count($files) . " files, all accounted for\n";
exit(0);
