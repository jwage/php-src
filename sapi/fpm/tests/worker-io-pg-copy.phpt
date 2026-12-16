--TEST--
FPM: worker mode - COPY through pgsql / pdo_pgsql does not hold up other requests
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';

/* the proxy stops reading the client for 2.5 s once the COPY starts, so a large
 * payload does not fit in the socket buffers; the COPY OUT starts at once and
 * its second row comes 1.5 s later */
$handler = <<<'PHP'
$pdoDsn = 'pgsql:' . str_replace(' ', ';', $dsn);
/* the first row is sent at once, the second 1.5 s later */
$slowRows = "(select repeat('a', 20000), pg_sleep(case when g = 1 then 0 else 1.5 end) from generate_series(1, 2) g)";
$rows = array_fill(0, 12000, str_repeat('x', 1000));
switch ($how) {
    case 'pg_copy_from':
        $c = pg_connect($dsn);
        pg_query($c, 'CREATE TEMP TABLE t (v text)');
        echo pg_copy_from($c, 't', $rows) ? '' : 'Error: copy_from ';
        echo pg_fetch_result(pg_query($c, 'select count(*) from t'), 0, 0) == 12000 ? '' : 'Error: count ';
        break;
    case 'pg_put_line':
        $c = pg_connect($dsn);
        pg_query($c, 'CREATE TEMP TABLE t (v text)');
        pg_query($c, 'COPY t FROM STDIN');
        foreach ($rows as $row) {
            pg_put_line($c, "$row\n");
        }
        pg_put_line($c, "\\.\n");
        echo pg_end_copy($c) ? '' : 'Error: end_copy ';
        echo pg_fetch_result(pg_query($c, 'select count(*) from t'), 0, 0) == 12000 ? '' : 'Error: count ';
        break;
    case 'pg_put_copy_data':
        $c = pg_connect($dsn);
        pg_query($c, 'CREATE TEMP TABLE t (v text)');
        pg_query($c, 'COPY t FROM STDIN');
        echo pg_put_copy_data($c, implode("\n", $rows) . "\n") === 1 ? '' : 'Error: put_copy_data ';
        echo pg_put_copy_end($c) === 1 ? '' : 'Error: put_copy_end ';
        pg_get_result($c);
        echo pg_fetch_result(pg_query($c, 'select count(*) from t'), 0, 0) == 12000 ? '' : 'Error: count ';
        break;
    case 'pg_copy_to':
        $c = pg_connect($dsn);
        $out = pg_copy_to($c, $slowRows);
        echo is_array($out) && count($out) === 2 ? '' : 'Error: copy_to ';
        break;
    case 'pdo_copy_from_array':
        $pdo = new PDO($pdoDsn);
        $pdo->exec('CREATE TEMP TABLE t (v text)');
        echo $pdo->pgsqlCopyFromArray('t', $rows) ? '' : 'Error: pdo copy ';
        break;
    case 'pdo_copy_to_array':
        $pdo = new PDO($pdoDsn);
        $out = $pdo->pgsqlCopyToArray($slowRows);
        echo is_array($out) && count($out) === 2 ? '' : 'Error: pdo copy to ';
        break;
}
PHP;

pgio_run('worker-io-pg-copy', $handler, [
    'pg_copy_from', 'pg_put_line', 'pg_put_copy_data', 'pg_copy_to', 'pdo_copy_from_array', 'pdo_copy_to_array',
], ['stall_conn' => ['*' => [1500, 2500]]]);

?>
Done
--EXPECT--
pg_copy_from: the quick request was served meanwhile: yes
pg_put_line: the quick request was served meanwhile: yes
pg_put_copy_data: the quick request was served meanwhile: yes
pg_copy_to: the quick request was served meanwhile: yes
pdo_copy_from_array: the quick request was served meanwhile: yes
pdo_copy_to_array: the quick request was served meanwhile: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
?>
