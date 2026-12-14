--TEST--
FPM: worker mode - a pgsql / pdo_pgsql round trip does not hold up other requests
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';

/* each of these ends in one or more round trips to the server, which the proxy
 * answers 1.5 s late while the switch file exists */
$handler = <<<'PHP'
$pdoDsn = 'pgsql:' . str_replace(' ', ';', $dsn);
switch ($how) {
    case 'lo_read':
        $c = pg_connect($dsn);
        pg_query($c, 'BEGIN');
        $lo = pg_lo_open($c, pg_lo_create($c), 'w+');
        pg_lo_write($lo, 'hello');
        pg_lo_seek($lo, 0, PGSQL_SEEK_SET);
        touch($slow);
        echo pg_lo_read($lo, 5) === 'hello' ? '' : 'Error: lo_read ', '';
        break;
    case 'lo_create':
        $c = pg_connect($dsn);
        touch($slow);
        echo pg_lo_create($c) ? '' : 'Error: lo_create ';
        break;
    case 'set_client_encoding':
        $c = pg_connect($dsn);
        touch($slow);
        echo pg_set_client_encoding($c, 'LATIN1') === 0 && pg_client_encoding($c) === 'LATIN1' ? '' : 'Error: encoding ';
        break;
    case 'set_client_encoding_auto':
        /* "auto" is the locale's character set: no round trip of its own that blocks */
        setlocale(LC_CTYPE, 'C.UTF-8');
        $c = pg_connect($dsn);
        pg_set_client_encoding($c, 'LATIN1');
        touch($slow);
        echo pg_set_client_encoding($c, 'auto') === 0 && pg_client_encoding($c) === 'UTF8' ? '' : 'Error: encoding auto ';
        setlocale(LC_CTYPE, 'C');
        break;
    case 'close_stmt':
        $c = pg_connect($dsn);
        pg_prepare($c, 's1', 'select 1');
        touch($slow);
        echo pg_close_stmt($c, 's1') ? '' : 'Error: close_stmt ';
        break;
    case 'pdo_lob_read':
        $pdo = new PDO($pdoDsn);
        $pdo->beginTransaction();
        $oid = $pdo->pgsqlLOBCreate();
        $s = $pdo->pgsqlLOBOpen($oid, 'w');
        fwrite($s, 'hello');
        fclose($s);
        $s = $pdo->pgsqlLOBOpen($oid, 'r');
        touch($slow);
        echo fread($s, 5) === 'hello' ? '' : 'Error: lob ';
        break;
    case 'pdo_close_stmt':
        $pdo = new PDO($pdoDsn, null, null, [PDO::ATTR_EMULATE_PREPARES => false]);
        $st = $pdo->prepare('select ?::int');
        $st->execute([1]);
        $st->fetchAll();
        touch($slow);
        $st = null;
        break;
    case 'socket_poll':
        $c = pg_connect($dsn);
        pg_send_query($c, 'select pg_sleep(1.5)');
        echo pg_socket_poll(pg_socket($c), 1, 0) === 1 ? '' : 'Error: poll ';
        break;
    /* these wait for the server without a libpq call that blocks: they must pass before and after */
    case 'get_result':
        $c = pg_connect($dsn);
        pg_send_query($c, 'select pg_sleep(1.5)');
        pg_get_result($c);
        break;
    case 'pdo_notify':
        $pdo = PDO::connect($pdoDsn);
        $pdo->exec('LISTEN pgio');
        $pdo->getNotify(PDO::FETCH_ASSOC, 1500);
        break;
}
@unlink($slow);
PHP;

pgio_run('worker-io-pg-roundtrips', $handler, [
    'lo_read', 'lo_create', 'set_client_encoding', 'set_client_encoding_auto', 'close_stmt', 'pdo_lob_read', 'pdo_close_stmt', 'socket_poll', 'get_result', 'pdo_notify',
]);

?>
Done
--EXPECT--
lo_read: the quick request was served meanwhile: yes
lo_create: the quick request was served meanwhile: yes
set_client_encoding: the quick request was served meanwhile: yes
set_client_encoding_auto: the quick request was served meanwhile: yes
close_stmt: the quick request was served meanwhile: yes
pdo_lob_read: the quick request was served meanwhile: yes
pdo_close_stmt: the quick request was served meanwhile: yes
socket_poll: the quick request was served meanwhile: yes
get_result: the quick request was served meanwhile: yes
pdo_notify: the quick request was served meanwhile: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
?>
