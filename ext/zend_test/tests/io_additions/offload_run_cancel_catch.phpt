--TEST--
php_offload_run(): the cancellation is an exception pending on return, false from the call, and no catch of the script takes it
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
register_shutdown_function(function () {
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});
zend_test_ioa_provider_install();
zend_test_ioa_cancel_once();
try {
    zend_test_offload_sleep(100);
    echo "not reached\n";
} catch (Throwable $e) {
    echo "caught\n";
} finally {
    echo "finally is skipped by the unwind\n";
}
echo "not reached\n";
?>
--EXPECT--
shutdown
