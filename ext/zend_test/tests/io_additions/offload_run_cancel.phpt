--TEST--
php_offload_run(): a wait cancelled with the unwind exception while the job runs makes it return false, after waiting for the helper that uses the caller's stack
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
$start = hrtime(true);
register_shutdown_function(function () use ($start) {
    // the cancellation did not unwind before the helper thread was done with the argument
    var_dump((hrtime(true) - $start) / 1e6 >= 95);
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

zend_test_ioa_provider_install();
zend_test_ioa_cancel_once();
zend_test_offload_sleep(100);
echo "not reached\n";
?>
--EXPECT--
bool(true)
shutdown
