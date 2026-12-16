--TEST--
FPM: worker mode - a request cut off inside a command, COPY or large object write does not hold up the next request of the child
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';
require_once __DIR__ . '/tester.inc';

/*
 * A request that max_execution_time ends while it waits for the server leaves its
 * connection in the middle of a command. Closing that connection (or making a
 * persistent one ready for the next request) must neither wait for the server to
 * finish the command nor loop on a COPY that never ends.
 */
$script = __DIR__ . '/worker-io-pg-abort.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $how = $_GET['how'];
    $persistent = str_starts_with($how, 'p_');
    $how = preg_replace('/^p_/', '', $how);
    $c = $persistent ? pg_pconnect($_GET['dsn']) : pg_connect($_GET['dsn']);
    if ($how === 'next') {
        echo 'next: ', pg_fetch_result(pg_query($c, 'select 41 + 1'), 0, 0);
        return;
    }
    switch ($how) {
        case 'query':
            pg_query($c, 'select pg_sleep(30)');
            break;
        case 'begin_query':
            pg_query($c, 'BEGIN');
            pg_query($c, 'select pg_sleep(30)');
            break;
        case 'copy_to':
            /* the second row comes after 30 s */
            pg_copy_to($c, "(select repeat('a', 20000), pg_sleep(case when g = 1 then 0 else 30 end) from generate_series(1, 2) g)");
            break;
        case 'send_fatal':
            pg_send_query($c, 'select pg_sleep(30)');
            trigger_error('cut off', E_USER_ERROR);
            break;
        case 'copy_fatal':
            pg_query($c, 'COPY (select 1) TO STDOUT');
            trigger_error('cut off', E_USER_ERROR);
            break;
        case 'lo_write':
            /* inside a transaction, as large objects have to be; the proxy takes no more than 100 kB */
            pg_query($c, 'BEGIN');
            $lo = pg_lo_open($c, pg_lo_create($c), 'w');
            pg_lo_write($lo, str_repeat('x', 4000000));
            break;
    }
    echo 'done ', $how;
}) ) {
}
PHP);

$stall = ['stall_conn' => ['*' => [100000, 60000]]];
/*
 * worker.concurrency 4: async mode, where connections are never persistent and
 * request_terminate_timeout ends a request that waits. 1: classic worker, where
 * pg_pconnect() keeps them for the next request, and a fatal error leaves the
 * request in the middle of a command (there the timeout would kill the child).
 */
$cases = [
    4 => ['query' => [], 'begin_query' => [], 'copy_to' => [], 'lo_write' => $stall],
    1 => ['send_fatal' => [], 'copy_fatal' => [], 'p_send_fatal' => [], 'p_copy_fatal' => []],
];
foreach ($cases as $concurrency => $hows) {
    $limits = $concurrency > 1 ? "request_terminate_timeout = 1\nphp_admin_value[max_execution_time] = 1" : '';
    $tester = new FPM\Tester(<<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = $concurrency
$limits
EOT);
    $tester->start();
    $tester->expectLogStartNotices();

    foreach ($hows as $how => $proxyCfg) {
        $proxy = pgio_proxy_start($proxyCfg);
        $started = microtime(true);
        [$first] = $tester->multiRequest([['query' => http_build_query(['how' => $how, 'dsn' => pgio_dsn($proxy['port'])])]], readTimeout: 25000);
        /* the next request on the same child, straight to the server, with the same kind of connection */
        $nextHow = str_starts_with($how, 'p_') ? 'p_next' : 'next';
        [$next] = $tester->multiRequest([['query' => http_build_query(['how' => $nextHow, 'dsn' => pgio_dsn($proxy['port'])])]], readTimeout: 10000);
        $took = microtime(true) - $started;
        echo "concurrency $concurrency, $how: ", str_contains((string) $first->getBody(), 'done') ? 'finished' : 'ended',
            ', ', $took < 10 ? 'early' : 'late', ', next request: ', trim((string) $next->getBody()), "\n";
        pgio_proxy_stop($proxy);
    }

    $tester->terminate();
    $tester->close();
}

?>
Done
--EXPECT--
concurrency 4, query: ended, early, next request: next: 42
concurrency 4, begin_query: ended, early, next request: next: 42
concurrency 4, copy_to: ended, early, next request: next: 42
concurrency 4, lo_write: ended, early, next request: next: 42
concurrency 1, send_fatal: ended, early, next request: next: 42
concurrency 1, copy_fatal: ended, early, next request: next: 42
concurrency 1, p_send_fatal: ended, early, next request: next: 42
concurrency 1, p_copy_fatal: ended, early, next request: next: 42
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-pg-abort.worker.src.php');
?>
