--TEST--
FPM: worker mode - max_execution_time ends a request that waits in libpq, and only that one
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';
require_once __DIR__ . '/tester.inc';

$script = __DIR__ . '/worker-io-pg-timeouts.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $how = $_GET['how'];
    if ($how === 'quick') {
        usleep(300000);
        echo 'done quick';
        return;
    }
    $c = pg_connect($_GET['dsn']);
    switch ($how) {
        case 'query':
            pg_query($c, 'select pg_sleep(30)');
            break;
        case 'copy_in':
            pg_query($c, 'CREATE TEMP TABLE t (v text)');
            pg_copy_from($c, 't', array_fill(0, 12000, str_repeat('x', 1000)));
            break;
        case 'copy_out':
            pg_copy_to($c, "(select repeat('a', 20000), pg_sleep(case when g = 1 then 0 else 30 end) from generate_series(1, 2) g)");
            break;
        case 'lo':
            pg_query($c, 'BEGIN');
            $lo = pg_lo_open($c, pg_lo_create($c), 'w+');
            touch($_GET['slow']);
            pg_lo_write($lo, 'x');
            break;
        case 'reset':
            pg_connection_reset($c);
            break;
        case 'cancel':
            pg_send_query($c, 'select pg_sleep(0.3)');
            pg_cancel_query($c);
            break;
    }
    echo 'done ', $how;
}) ) {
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
worker.script = $script
worker.concurrency = 4
request_terminate_timeout = 1
php_admin_value[max_execution_time] = 1
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$slowFile = sys_get_temp_dir() . '/worker-io-pg-timeouts.' . getmypid() . '.slow';
/* each of these would take longer than 30 s, or never end */
$proxies = [
    'query' => [],
    'copy_in' => ['stall_conn' => ['*' => [1500, 60000]]],
    'copy_out' => [],
    'lo' => ['slow_ms' => 4000],
    'reset' => ['delay_conn' => [1 => 60000]],
    'cancel' => ['delay_conn' => [1 => 60000]],
];
foreach ($proxies as $how => $proxyCfg) {
    $proxy = pgio_proxy_start($proxyCfg + ['slow_file' => $slowFile, 'slow_ms' => 1500]);
    $query = http_build_query(['how' => $how, 'dsn' => pgio_dsn($proxy['port']), 'slow' => $slowFile]);
    $started = microtime(true);
    [$a, $quick] = $tester->multiRequest([['query' => $query], ['query' => 'how=quick']], readTimeout: 25000);
    $took = microtime(true) - $started;
    echo $how, ': ',
        str_contains((string) $a->getBody(), 'done') ? 'finished' : 'ended', ', ',
        $took < 10 ? 'early' : 'late', ', other request: ', trim((string) $quick->getBody()), "\n";
    pgio_proxy_stop($proxy);
    @unlink($slowFile);
}

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
query: ended, early, other request: done quick
copy_in: ended, early, other request: done quick
copy_out: ended, early, other request: done quick
lo: ended, early, other request: done quick
reset: ended, early, other request: done quick
cancel: ended, early, other request: done quick
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-pg-timeouts.worker.src.php');
?>
