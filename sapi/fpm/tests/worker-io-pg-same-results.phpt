--TEST--
FPM: worker mode - pgsql / pdo_pgsql give the same results in a worker as without one
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';
require_once __DIR__ . '/tester.inc';

/* the calls that are made differently while other requests can run (libpq's
 * non-blocking interface, the server's large object functions, a cancel
 * connection) are run here and in a worker, and the output is compared */
$scenario = __DIR__ . '/worker-io-pg-same-results.scenario.php';
file_put_contents($scenario, <<<'PHP'
<?php
function scenario(string $dsn): string
{
    ob_start();
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('html_errors', '0');
    $c = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
    pg_query($c, 'CREATE TEMP TABLE t (id int, v text)');

    echo "-- queries\n";
    var_dump(pg_fetch_row(pg_query($c, "select 1, 'a'")));
    var_dump(pg_fetch_row(pg_query_params($c, 'select $1::int + 1, $2::text', [41, 'b'])));
    pg_prepare($c, 's', 'select $1::int * 2');
    var_dump(pg_fetch_row(pg_execute($c, 's', [21])));
    var_dump(pg_close_stmt($c, 's') !== false);
    var_dump(@pg_query($c, 'select nope'));
    var_dump(substr(pg_last_error($c), 0, 40));
    var_dump(pg_fetch_row(pg_query($c, "select repeat('x', 100000) = repeat('x', 100000)")));

    echo "-- copy\n";
    var_dump(pg_copy_from($c, 't', ["1\ta", "2\tb"]));
    var_dump(pg_copy_to($c, 't'));
    pg_query($c, 'COPY t FROM STDIN');
    var_dump(pg_put_line($c, "3\tc\n"), pg_put_line($c, "\\.\n"), pg_end_copy($c));
    pg_query($c, 'COPY t FROM STDIN');
    var_dump(pg_put_copy_data($c, "4\td\n"), pg_put_copy_end($c));
    var_dump(pg_get_result($c) !== false, pg_get_result($c));
    var_dump(pg_fetch_all(pg_query($c, 'select * from t order by id')));
    var_dump(@pg_copy_from($c, 'nonexistent_table', ["1\ta"]));
    var_dump(@pg_copy_to($c, 'nonexistent_table'));
    pg_query($c, 'COPY t FROM STDIN');
    var_dump(pg_put_copy_end($c, 'abandoned'), pg_get_result($c) !== false);
    pg_get_result($c);
    pg_query($c, 'COPY t TO STDOUT');
    var_dump(@pg_end_copy($c));
    var_dump(pg_fetch_row(pg_query($c, 'select count(*) from t')));

    echo "-- large objects\n";
    pg_query($c, 'BEGIN');
    $oid = pg_lo_create($c);
    var_dump(is_string($oid) || is_int($oid));
    $lo = pg_lo_open($c, $oid, 'w');
    var_dump(pg_lo_write($lo, 'hello world'), pg_lo_close($lo));
    $lo = pg_lo_open($c, $oid, 'r+');
    var_dump(pg_lo_read($lo, 5), pg_lo_tell($lo), pg_lo_seek($lo, 0, PGSQL_SEEK_SET), pg_lo_read($lo, 100));
    var_dump(pg_lo_seek($lo, -5, PGSQL_SEEK_END), pg_lo_tell($lo));
    pg_lo_seek($lo, 0, PGSQL_SEEK_SET);
    var_dump(pg_lo_read_all($lo));
    echo "\n";
    var_dump(pg_lo_truncate($lo, 3));
    pg_lo_seek($lo, 0, PGSQL_SEEK_SET);
    var_dump(pg_lo_read($lo, 100));
    pg_lo_close($lo);
    $file = tempnam(sys_get_temp_dir(), 'pgio');
    var_dump(pg_lo_export($c, $oid, $file), file_get_contents($file));
    file_put_contents($file, str_repeat('abc', 10000));
    $oid2 = pg_lo_import($c, $file);
    $lo = pg_lo_open($c, $oid2, 'r');
    var_dump(strlen(pg_lo_read($lo, 1000000)));
    pg_lo_close($lo);
    var_dump(pg_lo_unlink($c, $oid2));
    var_dump(@pg_lo_import($c, $file . '.nonexistent'));
    var_dump(@pg_lo_open($c, 4000000000, 'r'));
    var_dump(@pg_lo_unlink($c, 4000000000));
    var_dump(pg_lo_create($c, 3999999999) == 3999999999, pg_lo_unlink($c, 3999999999));
    pg_query($c, 'ROLLBACK');
    unlink($file);

    echo "-- encoding\n";
    var_dump(pg_set_client_encoding($c, 'LATIN1'), pg_client_encoding($c), pg_escape_string($c, "\xe9'"));
    var_dump(pg_set_client_encoding($c, 'nonsense'), pg_client_encoding($c));
    var_dump(pg_set_client_encoding($c, 'UTF8'), pg_client_encoding($c));

    echo "-- send\n";
    var_dump(pg_send_query($c, 'select 1; select 2'));
    while ($r = pg_get_result($c)) {
        var_dump(pg_fetch_row($r));
    }
    var_dump(pg_send_query_params($c, 'select $1::int', [7]), pg_fetch_row(pg_get_result($c)));
    pg_get_result($c);
    var_dump(pg_send_prepare($c, 's2', 'select $1::int + 1'), pg_get_result($c) !== false);
    pg_get_result($c);
    var_dump(pg_send_execute($c, 's2', [1]), pg_fetch_row(pg_get_result($c)));
    pg_get_result($c);
    var_dump(pg_send_query($c, 'select pg_sleep(0.2)'), pg_flush($c), pg_connection_busy($c));
    pg_get_result($c);
    var_dump(pg_send_query($c, "select length('" . str_repeat('y', 3000000) . "')"));
    var_dump(pg_fetch_row(pg_get_result($c)));
    pg_get_result($c);

    echo "-- cancel, reset\n";
    pg_send_query($c, 'select pg_sleep(5)');
    var_dump(pg_cancel_query($c));
    var_dump(pg_connection_reset($c), pg_ping($c), pg_connection_status($c) === PGSQL_CONNECTION_OK);
    var_dump(pg_fetch_row(pg_query($c, 'select 5')));
    pg_close($c);

    echo "-- pdo\n";
    $pdo = new PDO('pgsql:' . str_replace(' ', ';', $dsn), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('CREATE TEMP TABLE p (id int, v text)');
    $st = $pdo->prepare('insert into p values (?, ?)');
    $st->execute([1, 'a']);
    $st->execute([2, 'b']);
    var_dump($pdo->query('select * from p order by id')->fetchAll(PDO::FETCH_NUM));
    $st = $pdo->prepare('select * from p where id > ?');
    $st->execute([1]);
    var_dump($st->fetchAll(PDO::FETCH_ASSOC));
    $st = null;
    $st = $pdo->prepare('select generate_series(1, 5) g', [PDO::ATTR_PREFETCH => 0]);
    $st->execute();
    var_dump($st->fetchColumn(), $st->fetchColumn());
    $st = null;
    var_dump($pdo->query('select 6')->fetchColumn());
    $st = $pdo->prepare('select * from p order by id', [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL]);
    $st->execute();
    var_dump($st->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_LAST));
    $st = null;
    try {
        $pdo->query('select nope');
    } catch (PDOException $e) {
        var_dump(substr($e->getMessage(), 0, 60));
    }
    $pdo->beginTransaction();
    $oid = $pdo->pgsqlLOBCreate();
    $s = $pdo->pgsqlLOBOpen($oid, 'w');
    var_dump(fwrite($s, 'hello world'));
    fclose($s);
    $s = $pdo->pgsqlLOBOpen($oid, 'r');
    var_dump(fread($s, 5), ftell($s), fseek($s, 0), fread($s, 100), fseek($s, -3, SEEK_END), fread($s, 10));
    fclose($s);
    var_dump($pdo->pgsqlLOBUnlink($oid));
    $st = $pdo->prepare('select lo_import(?)');
    $pdo->rollBack();
    $pdo->exec('CREATE TEMP TABLE c (a int, b text)');
    var_dump($pdo->pgsqlCopyFromArray('c', ["1\tx", "2\ty"]));
    var_dump($pdo->pgsqlCopyToArray('c'));
    $file = tempnam(sys_get_temp_dir(), 'pgio');
    file_put_contents($file, "3\tz\n4\tw\n");
    var_dump($pdo->pgsqlCopyFromFile('c', $file));
    var_dump($pdo->pgsqlCopyToFile('c', $file), file_get_contents($file));
    unlink($file);
    try {
        $pdo->pgsqlCopyFromArray('nonexistent', ["1"]);
    } catch (PDOException $e) {
        var_dump(substr($e->getMessage(), 0, 40));
    }
    $pdo->exec('LISTEN pgio');
    $pdo->exec("NOTIFY pgio, 'payload'");
    $n = PDO::connect('pgsql:' . str_replace(' ', ';', $dsn))->getNotify(PDO::FETCH_ASSOC, 10);
    var_dump($n);
    $pdo = null;

    return ob_get_clean();
}
PHP);

$dsn = pgio_dsn();
require $scenario;
$expected = scenario($dsn);

$script = __DIR__ . '/worker-io-pg-same-results.worker.src.php';
file_put_contents($script, <<<PHP
<?php
require '$scenario';
while (php_worker_handle_request(function () {
    echo scenario("$dsn");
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
worker.script = $script
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();
[$response] = $tester->multiRequest([[]], readTimeout: 30000);
$actual = (string) $response->getBody();
$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

if (rtrim($actual) === rtrim($expected) && strlen($expected) > 1000) {
    echo "same\n";
} else {
    file_put_contents(__DIR__ . '/worker-io-pg-same-results.expected', $expected);
    file_put_contents(__DIR__ . '/worker-io-pg-same-results.actual', $actual);
    echo "different:\n", shell_exec('diff ' . escapeshellarg(__DIR__ . '/worker-io-pg-same-results.expected') . ' ' . escapeshellarg(__DIR__ . '/worker-io-pg-same-results.actual') . ' | head -40');
}

?>
--EXPECT--
same
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
foreach (['scenario.php', 'worker.src.php', 'expected', 'actual'] as $f) {
    @unlink(__DIR__ . "/worker-io-pg-same-results.$f");
}
?>
