--TEST--
php_offload_run_copy(): a job that has finished when the wait is cancelled, before the caller took the result, is abandoned once
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
register_shutdown_function(function () {
    // the job (5 ms) was done long before the cancellation (30 ms): abandoned on the calling thread
    var_dump(zend_test_offload_abandoned());
    usleep(200000);
    var_dump(zend_test_offload_abandoned());
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

zend_test_ioa_provider_install();
zend_test_ioa_cancel_once();
zend_test_offload_sleep_copy(5);
echo "not reached\n";
?>
--EXPECT--
int(1)
int(1)
shutdown
