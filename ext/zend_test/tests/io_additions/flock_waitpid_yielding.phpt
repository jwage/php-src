--TEST--
php_flock_yielding() and php_waitpid_yielding(): pause through the provider's timer where it can park the caller, block as flock() and waitpid() do elsewhere
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
echo "-- no provider: the plain blocking calls\n";
var_dump(zend_test_offload_flock_wait(40));
var_dump(zend_test_offload_waitpid(40));

echo "-- a provider that cannot park the caller: the same\n";
zend_test_ioa_provider_install(['yield' => false]);
var_dump(zend_test_offload_flock_wait(40));
var_dump(zend_test_offload_waitpid(40));
var_dump(zend_test_ioa_stats()['timers']);
zend_test_ioa_provider_uninstall();

echo "-- a provider that can: the wait is made of the provider's timers\n";
zend_test_ioa_provider_install();
var_dump(zend_test_offload_flock_wait(60));
var_dump(zend_test_ioa_stats()['timers'] >= 2);
var_dump(zend_test_offload_waitpid(60));
var_dump(zend_test_ioa_stats()['timers'] >= 4);
zend_test_ioa_provider_uninstall();
?>
--EXPECT--
-- no provider: the plain blocking calls
bool(true)
int(5)
-- a provider that cannot park the caller: the same
bool(true)
int(5)
int(0)
-- a provider that can: the wait is made of the provider's timers
bool(true)
bool(true)
int(5)
bool(true)
