--TEST--
pg_pconnect() opens a normal connection where the request can suspend
--EXTENSIONS--
pgsql
zend_test
--SKIPIF--
<?php
include("inc/skipif.inc");
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
include('inc/config.inc');

echo "-- no provider: the persistent connection is found again\n";
$a = pg_pconnect($conn_str);
$b = pg_pconnect($conn_str, PGSQL_CONNECT_FORCE_NEW);
var_dump(pg_get_pid($a) === pg_get_pid($b));

echo "-- a provider that can yield: a new connection each time\n";
var_dump(zend_test_ioa_provider_install());
$c = pg_pconnect($conn_str, PGSQL_CONNECT_FORCE_NEW);
$d = pg_pconnect($conn_str, PGSQL_CONNECT_FORCE_NEW);
var_dump(pg_get_pid($c) === pg_get_pid($d), pg_get_pid($c) === pg_get_pid($a));
zend_test_ioa_provider_uninstall();

echo "-- provider removed\n";
$e = pg_pconnect($conn_str);
var_dump(pg_get_pid($e) === pg_get_pid($a));
?>
--EXPECT--
-- no provider: the persistent connection is found again
bool(true)
-- a provider that can yield: a new connection each time
bool(true)
bool(false)
bool(false)
-- provider removed
bool(true)
