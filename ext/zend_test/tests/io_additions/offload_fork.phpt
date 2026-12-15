--TEST--
php_offload_run(): a forked child gets its own pool and pipes
--EXTENSIONS--
zend_test
pcntl
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
// a process with helper threads that forks: the leak check of the sanitizer reports "thread was not suspended"
if (getenv('SKIP_ASAN') || getenv('SKIP_MSAN')) die("skip fork with helper threads under a sanitizer");
?>
--FILE--
<?php
zend_test_ioa_provider_install(['early_ms' => 0]);

echo "-- the parent starts the pool and caches a pipe\n";
var_dump(zend_test_offload_sleep(10));

$pid = pcntl_fork();
if ($pid === 0) {
    // only the forking thread exists here: the child has to start helper threads of its own
    echo "child: ", var_export(zend_test_offload_sleep(10), true), "\n";
    echo "child: ", var_export(zend_test_offload_sleep_copy(10), true), "\n";
    exit(0);
}
pcntl_waitpid($pid, $status);
var_dump(pcntl_wexitstatus($status));

echo "-- the parent still works\n";
var_dump(zend_test_offload_sleep(10));
zend_test_ioa_provider_uninstall();
?>
--EXPECT--
-- the parent starts the pool and caches a pipe
bool(true)
child: true
child: true
int(0)
-- the parent still works
bool(true)
