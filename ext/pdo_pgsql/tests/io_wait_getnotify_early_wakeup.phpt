--TEST--
PDO PgSQL getNotify() with an IO provider that can yield that wakes up early: the timeout is waited out
--EXTENSIONS--
pdo_pgsql
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
require __DIR__ . '/config.inc';
require __DIR__ . '/../../../ext/pdo/tests/pdo_test.inc';
PDOTest::skip();
?>
--FILE--
<?php
require __DIR__ . '/../../../ext/pdo/tests/pdo_test.inc';
$db = PDOTest::test_factory(__DIR__ . '/common.phpt');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("LISTEN channel_io_wait_early");

// a provider that wakes up early after 10 ms although nothing is ready has not timed out
zend_test_ioa_provider_install(['early_ms' => 10]);
$start = hrtime(true);
var_dump($db->pgsqlGetNotify(PDO::FETCH_ASSOC, 300));
$ms = (hrtime(true) - $start) / 1e6;
var_dump($ms >= 290 && $ms < 3000);
zend_test_ioa_provider_uninstall();
?>
--EXPECTF--
Deprecated: Method PDO::pgsqlGetNotify() is deprecated since 8.5, use Pdo\Pgsql::getNotify() instead in %s on line %d
bool(false)
bool(true)
