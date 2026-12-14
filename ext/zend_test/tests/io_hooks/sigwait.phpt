--TEST--
IO hooks: SigWait times out with EAGAIN in the core and reaches the provider with one
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (!function_exists('zend_test_io_sigwait')) die('skip no sigwait');
?>
--FILE--
<?php
echo "-- no provider\n";
$r = zend_test_io_sigwait(50);
var_dump($r['ret'], $r['errno_name']);

echo "-- provider answering Unsupported\n";
zend_test_io_provider_install();
$r = zend_test_io_sigwait(50);
var_dump($r['ret'], $r['errno_name']);

echo "-- provider taking the signal\n";
zend_test_io_provider_answer('sigwait', 'done', 1);
$r = zend_test_io_sigwait(50);
var_dump($r['ret']);
var_dump(zend_test_io_provider_stats()['log']);
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- no provider
int(-1)
string(6) "EAGAIN"
-- provider answering Unsupported
int(-1)
string(6) "EAGAIN"
-- provider taking the signal
int(1)
array(2) {
  [0]=>
  string(7) "sigwait"
  [1]=>
  string(7) "sigwait"
}
