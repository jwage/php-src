--TEST--
php_flock_yielding(): a cancelled wait fails with ECANCELED and the exception pending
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
zend_test_offload_flock_blocked();
echo "not reached\n";
?>
--EXPECT--
shutdown
