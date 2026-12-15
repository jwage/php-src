<?php
/* Helpers of the worker-io-*.phpt tests: one request that blocks inside a call, a
 * second one that must be served meanwhile.
 *
 * worker_io_overlap() runs the request "slow" (the body of slow_request(), see below)
 * and, right behind it on the same child, the request "quick" that only answers.
 * The second request is sent 0.6s after the first, when the slow one is inside its call.
 * Every response ends with the time at which its request finished. When the slow
 * call hands the child over (yields), "quick" finishes long before "slow"; when the
 * call blocks the child, "quick" is not even accepted until "slow" is done. */

require_once __DIR__ . '/tester.inc';

/* Compiles a shim that is LD_PRELOADed into php-fpm and makes the libc calls
 * a request cannot poll (name lookups, unlink) as slow as a broken resolver or a
 * network file system would. IOSHIM_MS is the delay. Returns null without a compiler, and in a
 * sanitizer build: the runtime of a sanitizer has to be the first library loaded, so a library
 * preloaded into php-fpm stops it from starting. */
function worker_io_shim(string $dir): ?string
{
    if (PHP_OS_FAMILY !== 'Linux' || getenv('SKIP_ASAN') || getenv('SKIP_MSAN')) {
        return null;
    }
    $src = $dir . '/worker-io-shim.c';
    $so = $dir . '/worker-io-shim.so';
    file_put_contents($src, <<<'C'
#define _GNU_SOURCE
#include <dlfcn.h>
#include <netdb.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

static void nap(void)
{
    const char *ms = getenv("IOSHIM_MS");
    struct timespec ts = {0, 0};
    long v = ms ? atol(ms) : 0;
    ts.tv_sec = v / 1000;
    ts.tv_nsec = (v % 1000) * 1000000L;
    nanosleep(&ts, NULL);
}

/* reverse lookups */
int getnameinfo(const struct sockaddr *sa, socklen_t salen, char *host, socklen_t hostlen,
    char *serv, socklen_t servlen, int flags)
{
    int (*real)() = dlsym(RTLD_NEXT, "getnameinfo");
    nap();
    return real(sa, salen, host, hostlen, serv, servlen, flags);
}

/* forward lookups of names that start with "slow" */
int getaddrinfo(const char *node, const char *service, const struct addrinfo *hints, struct addrinfo **res)
{
    int (*real)() = dlsym(RTLD_NEXT, "getaddrinfo");
    if (node && strncmp(node, "slow", 4) == 0) {
        nap();
    }
    return real(node, service, hints, res);
}

/* resolver searches (dns_get_record, dns_check_record, getmxrr); the symbol is
 * res_nsearch with a recent glibc, __res_nsearch with an older one */
int res_nsearch(void *state, const char *dname, int class, int type, unsigned char *answer, int anslen)
{
    int (*real)() = dlsym(RTLD_NEXT, "res_nsearch");
    nap();
    return real(state, dname, class, type, answer, anslen);
}

int __res_nsearch(void *state, const char *dname, int class, int type, unsigned char *answer, int anslen)
{
    int (*real)() = dlsym(RTLD_NEXT, "__res_nsearch");
    nap();
    return real(state, dname, class, type, answer, anslen);
}

/* files whose name contains "sess_slow" take their time to delete */
int unlink(const char *path)
{
    int (*real)() = dlsym(RTLD_NEXT, "unlink");
    if (path && strstr(path, "sess_slow")) {
        nap();
    }
    return real(path);
}
C);
    $out = [];
    exec('cc -shared -fPIC -O1 -o ' . escapeshellarg($so) . ' ' . escapeshellarg($src) . ' -ldl 2>&1', $out, $rc);
    return $rc === 0 ? $so : null;
}

/* The CLI binary that runs the peers of the tests (a process that answers late). */
function worker_io_php(): ?string
{
    $php = getenv('TEST_PHP_EXECUTABLE');

    return $php && is_executable($php) ? $php : null;
}

/**
 * @param string $slow   body of slow_request(): the code of the request that blocks
 * @param string $quick  body of quick_request(), what the second request does
 * @param string $setup  code run once when the worker starts (its variables are globals)
 * @param string $ini    more lines for the pool section
 * @param int    $concurrency
 * @return array{slow: string, quick: string, slowEnd: float, quickEnd: float, total: float}
 */
function worker_io_overlap(string $slow, string $setup = '', string $ini = '', int $concurrency = 4, ?callable $beforeStart = null, string $quick = "echo 'quick';"): array
{
    $script = __DIR__ . '/worker-io-' . getmypid() . '.worker.src.php';
    /* worker_peer($code) starts a PHP CLI process that runs $code: the other end of a
     * connection that answers when it likes, without sharing the worker's event loop */
    $php = var_export(worker_io_php(), true);
    $prelude = "function worker_peer(string \$code) { return proc_open([$php, '-n', '-r', \$code], [], \$pipes); }\n";
    file_put_contents($script, "<?php\n$prelude$setup\nfunction slow_request() {\n$slow\n}\nfunction quick_request() {\n$quick\n}\n" . <<<'PHP'
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'slow') {
        slow_request();
    } else {
        quick_request();
    }
    printf('|%.4f', microtime(true));
})) {
}
PHP);

    $cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
clear_env = no
worker.script = $script
worker.concurrency = $concurrency
$ini
EOT;

    $tester = new FPM\Tester($cfg);
    if ($beforeStart) {
        $beforeStart();
    }
    $tester->start();
    $tester->expectLogStartNotices();

    $start = microtime(true);
    $r = $tester->multiRequest([['query' => 'who=slow'], ['query' => 'who=quick', 'delay' => 600000]], readTimeout: 30000);
    $total = microtime(true) - $start;
    $parts = array_map(fn ($x) => explode('|', trim($x->getBody())), $r);

    $tester->terminate();
    $tester->close();
    @unlink($script);

    return [
        'slow' => $parts[0][0],
        'quick' => $parts[1][0],
        'slowEnd' => (float) ($parts[0][1] ?? 0),
        'quickEnd' => (float) ($parts[1][1] ?? 0),
        'total' => $total,
        'start' => $start,
    ];
}

/* The quick request has to be answered at least $gap seconds before the slow one. */
function worker_io_served_meanwhile(array $r, float $gap = 0.6): string
{
    return $r['quickEnd'] > 0 && $r['quickEnd'] < $r['slowEnd'] - $gap ? 'yes' : 'no (slow ended at ' . round($r['slowEnd'] - $r['start'], 2) . 's, quick at ' . round($r['quickEnd'] - $r['start'], 2) . 's)';
}
