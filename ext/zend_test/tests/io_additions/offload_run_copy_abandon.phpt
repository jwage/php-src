--TEST--
php_offload_run_copy(): a wait cancelled while the job runs does not wait, the helper abandons the job on its own
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
register_shutdown_function(function () {
    // the cancellation came after about 30 ms, the job runs for 300 ms
    var_dump(zend_test_offload_abandoned());
    usleep(500000);
    var_dump(zend_test_offload_abandoned());
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

echo "-- a job that finishes in time is not abandoned\n";
zend_test_ioa_provider_install();
var_dump(zend_test_offload_sleep_copy(20));
var_dump(zend_test_offload_abandoned());

echo "-- the wait is cancelled while it runs\n";
zend_test_ioa_cancel_once();
zend_test_offload_sleep_copy(300);
echo "not reached\n";
?>
--EXPECT--
-- a job that finishes in time is not abandoned
bool(true)
int(0)
-- the wait is cancelled while it runs
int(0)
int(1)
shutdown
