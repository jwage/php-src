--TEST--
PDO pgsql with an IO provider that can yield: exec() whose wait is cancelled ends the request without a message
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

register_shutdown_function(function () {
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

zend_test_ioa_provider_install();
zend_test_ioa_cancel_once();
try {
    $db->exec("SELECT pg_sleep(30)");
} catch (Throwable $e) {
    echo "caught\n";
}
echo "not reached\n";
?>
--EXPECT--
shutdown
