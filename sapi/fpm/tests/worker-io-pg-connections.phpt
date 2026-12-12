--TEST--
FPM: worker mode - cancelling, resetting and connecting through pgsql / pdo_pgsql do not hold up other requests
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';

/* a second connection (the cancel request, the reconnect) is answered 1.5 s late;
 * "connect" and "pdo_connect" delay the first one: they poll already and must pass before and after */
$handler = <<<'PHP'
$pdoDsn = 'pgsql:' . str_replace(' ', ';', $dsn);
switch ($how) {
    case 'cancel':
        $c = pg_connect($dsn);
        pg_send_query($c, 'select pg_sleep(0.3)');
        echo pg_cancel_query($c) ? '' : 'Error: cancel ';
        break;
    case 'connection_reset':
        $c = pg_connect($dsn);
        echo pg_connection_reset($c) ? '' : 'Error: reset ';
        echo pg_fetch_result(pg_query($c, 'select 1'), 0, 0) == 1 ? '' : 'Error: query ';
        break;
    case 'ping':
        $c = pg_connect($dsn);
        @pg_query($c, 'select pg_terminate_backend(pg_backend_pid())');
        echo pg_ping($c) ? '' : 'Error: ping ';
        break;
    case 'pdo_cancel':
        $pdo = new PDO($pdoDsn);
        $st = $pdo->prepare('select generate_series(1, 300000)', [PDO::ATTR_PREFETCH => 0]);
        $st->execute();
        $st->fetch();
        $st = null; /* aborts the running query with a cancel request */
        break;
    case 'connect':
        $c = pg_connect($dsn);
        echo $c ? '' : 'Error: connect ';
        break;
    case 'pdo_connect':
        $pdo = new PDO($pdoDsn);
        break;
}
PHP;

pgio_run('worker-io-pg-connections', $handler, [
    'cancel', 'pdo_cancel', 'connection_reset', 'ping', 'connect', 'pdo_connect',
], fn ($how) => $how === 'connect' || $how === 'pdo_connect' ? ['delay_conn' => [0 => 1500]] : ['delay_conn' => [1 => 1500]]);

?>
Done
--EXPECT--
cancel: the quick request was served meanwhile: yes
pdo_cancel: the quick request was served meanwhile: yes
connection_reset: the quick request was served meanwhile: yes
ping: the quick request was served meanwhile: yes
connect: the quick request was served meanwhile: yes
pdo_connect: the quick request was served meanwhile: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
?>
