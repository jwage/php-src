--TEST--
IO hooks: a Timer waits in the core without a provider, reaches the provider with one
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
// No provider: the core sleeps for the deadline
$r = zend_test_io_sleep(100);
var_dump($r['interrupted'], $r['elapsed_ms'] >= 95, $r['elapsed_ms'] < 2000);
$r = zend_test_io_sleep(0);
var_dump($r['elapsed_ms'] < 50);

// A provider that answers Unsupported leaves the wait to the core
zend_test_io_provider_install();
$r = zend_test_io_sleep(100);
var_dump($r['elapsed_ms'] >= 95);
$s = zend_test_io_provider_stats();
var_dump($s['calls']['timer'], $s['log']);
var_dump($s['last']['timer']['remaining_ms'] > 50, $s['last']['timer']['remaining_ms'] <= 100);

// A provider that completes the Timer returns at once, whatever the deadline
zend_test_io_provider_answer('timer', 'done');
$r = zend_test_io_sleep(5000);
var_dump($r['interrupted'], $r['elapsed_ms'] < 1000);
$s = zend_test_io_provider_stats();
var_dump($s['last']['timer']['remaining_ms'] > 4000);

// An infinite wait reaches the provider as an infinite deadline
zend_test_io_sleep(-1);
var_dump(zend_test_io_provider_stats()['last']['timer']['infinite']);

// Interrupted is reported to the caller
zend_test_io_provider_answer('timer', 'interrupted');
var_dump(zend_test_io_sleep(5000)['interrupted']);

// Cancellation: an exception and FAILURE
zend_test_io_provider_answer('timer', 'throw');
try {
    zend_test_io_sleep(5000);
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECT--
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
int(1)
array(1) {
  [0]=>
  string(5) "timer"
}
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
Exception: zend_test IO provider cancelled the operation
