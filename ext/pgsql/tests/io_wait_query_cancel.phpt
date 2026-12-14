--TEST--
pgsql with an IO provider that can yield: a query whose wait is cancelled ends the request at once, without a message of its own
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

$start = hrtime(true);
register_shutdown_function(function () use ($start) {
    zend_test_ioa_provider_uninstall();
    // no message of the query, and the 30 s of the query were not waited for
    echo "done: ", (hrtime(true) - $start) / 1e9 < 10 ? "in time" : "late", "\n";
});

$db = pg_connect($conn_str);
var_dump(zend_test_ioa_provider_install());
zend_test_ioa_cancel_once();
// the wait for the answer is the first one
pg_query($db, "SELECT pg_sleep(30)");
echo "not reached\n";
?>
--EXPECT--
bool(true)
done: in time
