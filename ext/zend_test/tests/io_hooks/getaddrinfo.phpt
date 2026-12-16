--TEST--
IO hooks: GetAddrInfo and GetNameInfo run in the core, or are answered by the provider
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
echo "-- no provider\n";
$r = zend_test_io_getaddrinfo('127.0.0.1', 2000);
var_dump($r['ret'], $r['addresses']);
$r = zend_test_io_getnameinfo('127.0.0.1', 2000);
var_dump($r['ret'], $r['host'] !== '', $r['service']);

echo "-- provider answering Unsupported: the core resolves\n";
zend_test_io_provider_install();
// A numeric address is converted by the core without an operation
$r = zend_test_io_getaddrinfo('127.0.0.1', 2000);
var_dump($r['ret'], $r['addresses'], zend_test_io_provider_stats()['calls']['getaddrinfo']);
$r = zend_test_io_getaddrinfo('localhost', 2000);
var_dump($r['ret'], in_array('127.0.0.1', $r['addresses']));
$r = zend_test_io_getnameinfo('127.0.0.1', 2000);
var_dump($r['ret']);
$s = zend_test_io_provider_stats();
var_dump($s['calls']['getaddrinfo'], $s['calls']['getnameinfo'], $s['log']);
var_dump($s['last']['getaddrinfo']['remaining_ms'] > 1000);

echo "-- provider resolving\n";
zend_test_io_provider_answer('getaddrinfo', 'fake');
zend_test_io_provider_answer('getnameinfo', 'fake');
$r = zend_test_io_getaddrinfo('no-such-host.invalid', 2000);
var_dump($r['ret'], $r['addresses']);
$r = zend_test_io_getnameinfo('192.0.2.1', 2000);
var_dump($r['ret'], $r['host'], $r['service']);

echo "-- a result the op cannot have\n";
zend_test_io_provider_answer('getaddrinfo', 'done', 0);
$r = zend_test_io_getaddrinfo('localhost', 2000);
var_dump($r['ret'] != 0);

echo "-- cancelled\n";
zend_test_io_provider_answer('getaddrinfo', 'throw');
try {
    zend_test_io_getaddrinfo('localhost', 2000);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- no provider
int(0)
array(1) {
  [0]=>
  string(9) "127.0.0.1"
}
int(0)
bool(true)
string(1) "0"
-- provider answering Unsupported: the core resolves
int(0)
array(1) {
  [0]=>
  string(9) "127.0.0.1"
}
int(0)
int(0)
bool(true)
int(0)
int(1)
int(1)
array(2) {
  [0]=>
  string(11) "getaddrinfo"
  [1]=>
  string(11) "getnameinfo"
}
bool(true)
-- provider resolving
int(0)
array(1) {
  [0]=>
  string(11) "10.11.12.13"
}
int(0)
string(16) "provider.example"
string(8) "provider"
-- a result the op cannot have
bool(true)
-- cancelled
zend_test IO provider cancelled the operation
