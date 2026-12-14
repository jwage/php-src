--TEST--
pgsql with an IO provider that can yield: a command sent by this request does not wait for results it has not read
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

$db = pg_connect($conn_str);
$result = pg_query($db, "SELECT 1 AS a");

foreach ([false, true] as $handler) {
    $handler ? zend_test_ioa_provider_install() : zend_test_ioa_provider_uninstall();

    // like PQexec(), a function that runs a command on its own throws away what the
    // request left unread; it does not wait for someone to read it
    pg_send_query($db, "SELECT pg_sleep(0.2)");
    $start = hrtime(true);
    var_dump(pg_field_type($result, 0));
    var_dump(pg_ping($db));
    var_dump((hrtime(true) - $start) / 1e9 < 5);
}
zend_test_ioa_provider_uninstall();
?>
--EXPECT--
string(4) "int4"
bool(true)
bool(true)
string(4) "int4"
bool(true)
bool(true)
