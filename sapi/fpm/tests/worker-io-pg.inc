<?php

/*
 * Helpers for the worker-io-pg-*.phpt tests: they show that a call into libpq
 * does not hold up the other requests of an async worker. A request that stays
 * inside libpq has to be made slow on purpose, so the tests reach the server
 * through a small TCP proxy that can
 *  - delay everything on the Nth connection (a slow connect, a slow cancel),
 *  - stop reading from the client after some bytes (a server that does not
 *    take a large COPY or query),
 *  - delay the server's answers while a switch file exists (a slow round trip).
 * It needs a reachable Postgres, named by PGSQL_TEST_CONNSTR as the ext/pgsql
 * tests do (for example "host=localhost dbname=postgres user=postgres").
 */

function pgio_skipif(): void
{
    include __DIR__ . '/skipif.inc';
    if (PHP_OS_FAMILY !== 'Linux') {
        die('skip Linux');
    }
    if (!extension_loaded('zend_test') || !extension_loaded('pgsql')) {
        die('skip pgsql and zend_test required');
    }
    if (!getenv('PGSQL_TEST_CONNSTR')) {
        die('skip PGSQL_TEST_CONNSTR is not set');
    }
    // CI sets it whether or not a server is there: the ext/pgsql tests skip the same way
    $connection = @pg_connect(getenv('PGSQL_TEST_CONNSTR'));
    if (!$connection) {
        die('skip no PostgreSQL server reachable through PGSQL_TEST_CONNSTR');
    }
    pg_close($connection);
}

/** The settings of PGSQL_TEST_CONNSTR as host, port, dbname, user, password. */
function pgio_server(): array
{
    $settings = ['host' => 'localhost', 'port' => '5432', 'dbname' => 'postgres', 'user' => 'postgres', 'password' => ''];
    preg_match_all('/(\w+)=(\S+)/', (string) getenv('PGSQL_TEST_CONNSTR'), $m, PREG_SET_ORDER);
    foreach ($m as [, $key, $value]) {
        $settings[$key] = $value;
    }
    return $settings;
}

/** A connection string for the server, optionally through the proxy at 127.0.0.1:$port. */
function pgio_dsn(?int $proxyPort = null): string
{
    $s = pgio_server();
    if ($proxyPort !== null) {
        $s['host'] = '127.0.0.1';
        $s['port'] = (string) $proxyPort;
    }
    $dsn = "host={$s['host']} port={$s['port']} dbname={$s['dbname']} user={$s['user']}";
    return $s['password'] !== '' ? "$dsn password={$s['password']}" : $dsn;
}

const PGIO_PROXY = <<<'PHP'
<?php
// usage: proxy.php <json config> ; prints its port on the first line
//   upstream: [host, port]
//   delay_conn: {index: ms}       nothing happens on that connection for ms
//   stall_conn: {index: [after_bytes, ms]}  stops reading the client for ms once that many bytes passed
//   slow_file / slow_ms           answers are held back for slow_ms while slow_file exists
$cfg = json_decode($argv[1], true);
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
echo parse_url('tcp://' . stream_socket_get_name($srv, false), PHP_URL_PORT), "\n";
fflush(STDOUT);
$conns = [];
$count = 0;
$now = fn () => microtime(true);
while (true) {
    $read = [$srv];
    $write = [];
    $t = $now();
    foreach ($conns as $id => &$c) {
        if ($c['u'] === null) {
            if ($t < $c['start']) {
                continue;
            }
            $c['u'] = @stream_socket_client('tcp://' . $cfg['upstream'][0] . ':' . $cfg['upstream'][1], $en, $es, 10);
            if (!$c['u']) {
                fclose($c['c']);
                unset($conns[$id]);
                continue;
            }
            stream_set_blocking($c['u'], false);
        }
        if ($t >= $c['stall_until'] && strlen($c['b1']) < 65536 && !$c['cdone']) {
            $read[] = $c['c'];
        }
        if ($c['b1'] !== '') {
            $write[] = $c['u'];
        }
        if (!$c['udone']) {
            $read[] = $c['u'];
        }
        if ($c['b2'] && $c['b2'][0][0] <= $t) {
            $write[] = $c['c'];
        }
    }
    unset($c);
    $e = null;
    if (@stream_select($read, $write, $e, 0, 20000) === false) {
        continue;
    }
    $t = $now();
    foreach ($read as $s) {
        if ($s === $srv) {
            $client = stream_socket_accept($srv, 0);
            stream_set_blocking($client, false);
            $i = $count++;
            $conns[$i] = ['c' => $client, 'u' => null, 'start' => $t + ($cfg['delay_conn'][$i] ?? $cfg['delay_conn']['*'] ?? 0) / 1000,
                'b1' => '', 'b2' => [], 'total' => 0, 'stall' => $cfg['stall_conn'][$i] ?? $cfg['stall_conn']['*'] ?? null,
                'stall_until' => 0, 'cdone' => false, 'udone' => false];
        }
    }
    foreach ($conns as $id => &$c) {
        if (in_array($c['c'], $read, true)) {
            $d = fread($c['c'], 65536);
            if ($d === '' || $d === false) {
                if (feof($c['c'])) {
                    $c['cdone'] = true;
                }
            } else {
                $c['b1'] .= $d;
                $c['total'] += strlen($d);
                if ($c['stall'] && $c['total'] >= $c['stall'][0]) {
                    $c['stall_until'] = $t + $c['stall'][1] / 1000;
                    $c['stall'] = null;
                }
            }
        }
        if ($c['u'] !== null && in_array($c['u'], $read, true)) {
            $d = fread($c['u'], 65536);
            if ($d === '' || $d === false) {
                if (feof($c['u'])) {
                    $c['udone'] = true;
                }
            } else {
                clearstatcache();
                $slow = isset($cfg['slow_file']) && file_exists($cfg['slow_file']);
                $c['b2'][] = [$t + ($slow ? $cfg['slow_ms'] / 1000 : 0), $d];
            }
        }
        if ($c['u'] !== null && in_array($c['u'], $write, true) && $c['b1'] !== '') {
            $n = fwrite($c['u'], $c['b1']);
            $c['b1'] = (string) substr($c['b1'], (int) $n);
        }
        if (in_array($c['c'], $write, true) && $c['b2'] && $c['b2'][0][0] <= $t) {
            $n = fwrite($c['c'], $c['b2'][0][1]);
            $c['b2'][0][1] = (string) substr($c['b2'][0][1], (int) $n);
            if ($c['b2'][0][1] === '') {
                array_shift($c['b2']);
            }
        }
        if ($c['u'] !== null && $c['cdone'] && $c['b1'] === '') {
            @stream_socket_shutdown($c['u'], STREAM_SHUT_WR);
        }
        if ($c['udone'] && !$c['b2']) {
            fclose($c['c']);
            fclose($c['u']);
            unset($conns[$id]);
        }
    }
    unset($c);
}
PHP;

/** Starts the proxy; returns [port, process, script file]. */
function pgio_proxy_start(array $cfg = []): array
{
    $s = pgio_server();
    $cfg += ['upstream' => [$s['host'], $s['port']]];
    $file = tempnam(sys_get_temp_dir(), 'pgio') . '.php';
    file_put_contents($file, PGIO_PROXY);
    $proc = proc_open([PHP_BINARY, '-n', $file, json_encode($cfg)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int) trim(fgets($pipes[1]));
    if (!$port) {
        die("the proxy did not start\n");
    }
    return ['port' => $port, 'proc' => $proc, 'file' => $file, 'pipe' => $pipes[1]];
}

function pgio_proxy_stop(array $proxy): void
{
    proc_terminate($proxy['proc'], 9);
    proc_close($proxy['proc']);
    @unlink($proxy['file']);
}

/** The time at the end of a response body that ends in microtime(true). */
function pgio_end(object $response): float
{
    return (float) preg_replace('/[^0-9.]/', '', substr(trim($response->getBody()), -18));
}

/**
 * Runs each of $hows on the worker next to a quick request and says whether the
 * quick one was served while the request was still inside libpq.
 *
 * @param string         $handler   PHP code of the request handler. It sees $how (the
 *                                  request's "how" parameter), $dsn (a libpq connection
 *                                  string for the proxy) and $slow (the proxy's switch
 *                                  file: while it exists the server's answers are held back).
 * @param array|callable $proxyCfg  proxy settings, or a function of $how returning them
 */
function pgio_run(string $name, string $handler, array $hows, array|callable $proxyCfg = [], string $extraConfig = ''): void
{
    require_once __DIR__ . '/tester.inc';

    $script = __DIR__ . "/$name.worker.src.php";
    $slowFile = sys_get_temp_dir() . "/$name." . getmypid() . '.slow';
    file_put_contents($script, "<?php\nwhile (php_worker_handle_request(function () {\n"
        . "\$how = \$_GET['how']; \$dsn = \$_GET['dsn'] ?? ''; \$slow = \$_GET['slow'] ?? '';\n"
        . "if (\$how === 'quick') { usleep(300000); echo microtime(true); return; }\n"
        . "$handler\n"
        . "echo microtime(true);\n"
        . "})) {\n}\n");

    $cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 4
$extraConfig
EOT;

    $tester = new FPM\Tester($cfg);
    $tester->start();
    $tester->expectLogStartNotices();

    foreach ($hows as $how) {
        $proxy = pgio_proxy_start((is_callable($proxyCfg) ? $proxyCfg($how) : $proxyCfg) + ['slow_file' => $slowFile, 'slow_ms' => 1500]);
        $query = http_build_query(['how' => $how, 'dsn' => pgio_dsn($proxy['port']), 'slow' => $slowFile]);
        $started = microtime(true);
        [$slowResponse, $quick] = $tester->multiRequest([['query' => $query], ['query' => 'how=quick']], readTimeout: 20000);
        $body = trim((string) $slowResponse->getBody());
        if (preg_match('/warning|error|fatal|exception/i', $body)) {
            echo "$how: failed: $body\n";
        } elseif (pgio_end($slowResponse) - $started < 1.0) {
            echo "$how: failed: the request was not slow\n";
        } else {
            echo "$how: the quick request was served meanwhile: ", pgio_end($quick) < pgio_end($slowResponse) - 0.8 ? 'yes' : 'no', "\n";
        }
        pgio_proxy_stop($proxy);
        @unlink($slowFile);
    }

    $tester->terminate();
    $tester->expectLogTerminatingNotices();
    $tester->close();
    @unlink($script);
}
