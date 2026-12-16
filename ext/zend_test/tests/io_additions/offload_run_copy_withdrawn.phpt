--TEST--
php_offload_run_copy(): a job no helper thread has taken when the wait is cancelled is withdrawn and abandoned once
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
register_shutdown_function(function () {
    // the abandon callback ran on the calling thread, right when the cancellation was handled
    var_dump(zend_test_offload_abandoned());
    usleep(1400000);
    // the withdrawn job never ran, and nothing runs it later or abandons it again
    var_dump(zend_test_offload_abandoned());
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

zend_test_ioa_provider_install();
// every helper thread of the pool (4 by default) is busy for a second
zend_test_offload_occupy(4, 1000);
var_dump(zend_test_offload_abandoned());

// the job is queued behind them; the wait is cancelled after 30 ms
zend_test_ioa_cancel_once();
zend_test_offload_sleep_copy(1);
echo "not reached\n";
?>
--EXPECT--
int(0)
int(1)
int(1)
shutdown
