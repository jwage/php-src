--TEST--
pgsql with an IO provider that can yield: pg_get_result() whose wait is cancelled ends the request without a message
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

register_shutdown_function(function () {
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

$db = pg_connect($conn_str);
pg_send_query($db, "SELECT pg_sleep(30)");
zend_test_ioa_provider_install();
zend_test_ioa_cancel_once();
pg_get_result($db);
echo "not reached\n";
?>
--EXPECT--
shutdown
