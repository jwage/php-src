--TEST--
pgsql with an IO provider that can yield: pg_end_copy() ends a copy in and a copy out without leaving the connection busy
--EXTENSIONS--
pgsql
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
include("inc/skipif.inc");
?>
--FILE--
<?php
include('inc/config.inc');
$table = 'io_wait_copy_end';

$db = pg_connect($conn_str);
pg_query($db, "CREATE TABLE $table (id int, val text)");

foreach ([false, true] as $handler) {
    $handler ? zend_test_ioa_provider_install(['early_ms' => 10]) : zend_test_ioa_provider_uninstall();
    pg_query($db, "TRUNCATE $table");

    // a copy in
    pg_query($db, "COPY $table FROM STDIN");
    var_dump(pg_put_line($db, "1\tone\n"));
    var_dump(pg_put_line($db, "\\.\n"));
    var_dump(pg_end_copy($db));

    // a copy out that is ended before its rows are read
    pg_query($db, "INSERT INTO $table SELECT g, 'row' FROM generate_series(2, 2000) g");
    pg_query($db, "COPY $table TO STDOUT");
    var_dump(pg_end_copy($db));

    // the connection is idle again
    var_dump(pg_fetch_result(pg_query($db, "SELECT count(*) FROM $table"), 0, 0));
    var_dump(pg_transaction_status($db) === PGSQL_TRANSACTION_IDLE);

    // no copy at all
    var_dump(@pg_end_copy($db));
}
zend_test_ioa_provider_uninstall();
?>
--CLEAN--
<?php
include('inc/config.inc');

$db = pg_connect($conn_str);
pg_query($db, "DROP TABLE IF EXISTS io_wait_copy_end");
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
string(4) "2000"
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
string(4) "2000"
bool(true)
bool(false)
