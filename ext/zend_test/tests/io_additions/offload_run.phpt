--TEST--
php_offload_run(): runs on a helper thread only where the provider can park the caller, and waits for the end however often the provider answers early
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php

function took(callable $f): float {
    $start = hrtime(true);
    $f();
    return (hrtime(true) - $start) / 1e6;
}

echo "-- no provider: the function runs in the caller\n";
var_dump(zend_test_offload_sleep(1));

echo "-- a provider of the PR's API that is not the additions': the function runs in the caller\n";
zend_test_io_provider_install();
var_dump(zend_test_offload_sleep(1));
zend_test_io_provider_uninstall();

echo "-- a provider that cannot park the caller now: the function runs in the caller\n";
zend_test_ioa_provider_install(['yield' => false]);
var_dump(zend_test_offload_sleep(1));
var_dump(zend_test_ioa_stats());
zend_test_ioa_provider_uninstall();

echo "-- a provider that can: it runs on a helper thread, and the caller is back only when it has finished\n";
zend_test_ioa_provider_install();
$other = null;
var_dump(took(function () use (&$other) { $other = zend_test_offload_sleep(100); }) >= 95);
var_dump($other);
var_dump(zend_test_ioa_stats()['polls'] >= 1);
zend_test_ioa_provider_uninstall();

echo "-- a provider that wakes early with nothing ready: the wait goes on until the job has finished\n";
zend_test_ioa_provider_install(['early_ms' => 5]);
for ($i = 0; $i < 3; $i++) {
    $other = null;
    var_dump(took(function () use (&$other) { $other = zend_test_offload_sleep(100); }) >= 95);
    var_dump($other);
}
var_dump(zend_test_ioa_stats()['polls'] >= 3 * 5);
zend_test_ioa_provider_uninstall();

echo "-- a provider whose wait on a descriptor fails: the wait does not spin, it falls back to waiting for the thread\n";
zend_test_ioa_provider_install(['fail_poll' => true]);
$other = null;
var_dump(took(function () use (&$other) { $other = zend_test_offload_sleep(100); }) >= 95);
var_dump($other);
var_dump(zend_test_ioa_stats()['polls']);
zend_test_ioa_provider_uninstall();

echo "-- the provider is gone: the function runs in the caller again\n";
var_dump(zend_test_offload_sleep(1));
?>
--EXPECT--
-- no provider: the function runs in the caller
bool(false)
-- a provider of the PR's API that is not the additions': the function runs in the caller
bool(false)
-- a provider that cannot park the caller now: the function runs in the caller
bool(false)
array(2) {
  ["polls"]=>
  int(0)
  ["timers"]=>
  int(0)
}
-- a provider that can: it runs on a helper thread, and the caller is back only when it has finished
bool(true)
bool(true)
bool(true)
-- a provider that wakes early with nothing ready: the wait goes on until the job has finished
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
-- a provider whose wait on a descriptor fails: the wait does not spin, it falls back to waiting for the thread
bool(true)
bool(true)
int(1)
-- the provider is gone: the function runs in the caller again
bool(false)
