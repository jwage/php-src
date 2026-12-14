--TEST--
pgsql without an IO provider, and with one that cannot yield: libpq blocks as it always did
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

function run($db, $label) {
    $polls = zend_test_ioa_stats()['polls'] ?? 0;
    $r = pg_query($db, "SELECT pg_sleep(0.1), 1 AS a");
    var_dump(pg_fetch_result($r, 0, 'a'));
    var_dump(pg_query_params($db, "SELECT $1::int", [7]) !== false);
    var_dump(pg_send_query($db, "SELECT 2") === true);
    var_dump(pg_fetch_result(pg_get_result($db), 0, 0));
    pg_get_result($db);
    var_dump(pg_ping($db));
    var_dump(pg_set_client_encoding($db, 'UTF8'));
    var_dump(pg_lo_unlink($db, pg_lo_create($db)));
    echo $label, ": ", (zend_test_ioa_stats()['polls'] ?? 0) - $polls, " waits\n";
}

echo "-- no provider\n";
run($db, "none");

echo "-- a provider that cannot yield\n";
zend_test_ioa_provider_install(['yield' => false]);
var_dump(zend_test_ioa_can_yield());
run($db, "no yield");
zend_test_ioa_provider_uninstall();

echo "-- a provider that can yield\n";
zend_test_ioa_provider_install();
run($db, "yield");
var_dump(zend_test_ioa_stats()['polls'] > 0);
zend_test_ioa_provider_uninstall();
?>
--EXPECTF--
-- no provider
string(1) "1"
bool(true)
bool(true)
string(1) "2"
bool(true)
int(0)
bool(true)
none: 0 waits
-- a provider that cannot yield
bool(false)
string(1) "1"
bool(true)
bool(true)
string(1) "2"
bool(true)
int(0)
bool(true)
no yield: 0 waits
-- a provider that can yield
string(1) "1"
bool(true)
bool(true)
string(1) "2"
bool(true)
int(0)
bool(true)
yield: %d waits
bool(true)
