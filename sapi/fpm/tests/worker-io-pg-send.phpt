--TEST--
FPM: worker mode - sending a large query through pgsql / pdo_pgsql does not hold up other requests
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';

/* the proxy stops reading the client for 2.5 s once the query starts to arrive,
 * and the query does not fit in the socket buffers */
$handler = <<<'PHP'
$pdoDsn = 'pgsql:' . str_replace(' ', ';', $dsn);
$big = str_repeat('x', 24 * 1024 * 1024);
switch ($how) {
    case 'pg_query':
        $c = pg_connect($dsn);
        $r = pg_query($c, "select length('$big')");
        echo pg_fetch_result($r, 0, 0) == strlen($big) ? '' : 'Error: query ';
        break;
    case 'pg_query_params':
        $c = pg_connect($dsn);
        $r = pg_query_params($c, 'select length($1::text)', [$big]);
        echo pg_fetch_result($r, 0, 0) == strlen($big) ? '' : 'Error: params ';
        break;
    case 'pg_send_query':
        $c = pg_connect($dsn);
        echo pg_send_query($c, "select length('$big')") ? '' : 'Error: send ';
        $r = pg_get_result($c);
        echo pg_fetch_result($r, 0, 0) == strlen($big) ? '' : 'Error: result ';
        break;
    case 'pg_send_query_params':
        $c = pg_connect($dsn);
        echo pg_send_query_params($c, 'select length($1::text)', [$big]) ? '' : 'Error: send ';
        $r = pg_get_result($c);
        echo pg_fetch_result($r, 0, 0) == strlen($big) ? '' : 'Error: result ';
        break;
    case 'pdo_execute':
        $pdo = new PDO($pdoDsn, null, null, [PDO::ATTR_EMULATE_PREPARES => false]);
        $st = $pdo->prepare('select length(?::text)');
        $st->execute([$big]);
        echo $st->fetchColumn() == strlen($big) ? '' : 'Error: pdo ';
        break;
}
PHP;

pgio_run('worker-io-pg-send', $handler, [
    'pg_query', 'pg_query_params', 'pg_send_query', 'pg_send_query_params', 'pdo_execute',
], ['stall_conn' => ['*' => [3000, 2500]]]);

?>
Done
--EXPECT--
pg_query: the quick request was served meanwhile: yes
pg_query_params: the quick request was served meanwhile: yes
pg_send_query: the quick request was served meanwhile: yes
pg_send_query_params: the quick request was served meanwhile: yes
pdo_execute: the quick request was served meanwhile: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
?>
