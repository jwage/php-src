--TEST--
IO hooks: data and descriptor operations reach the provider, syscall first unless the provider asks otherwise
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
// Capabilities of the provider (PHP_IO_HOOKS_F_*)
const F_FILES = 1;
const F_DIRECT_DATA = 2;
const F_DIRECT_ACCEPT = 4;

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

echo "-- no provider\n";
var_dump(zend_test_io_send($b, "hello", 1000)['ret']);
$r = zend_test_io_recv($a, 100, 1000);
var_dump($r['ret'], $r['data']);
var_dump(zend_test_io_write($b, "world", 1000)['ret']);
$r = zend_test_io_read($a, 100, 1000);
var_dump($r['ret'], $r['data']);

echo "-- provider, syscall first: nothing reaches it while the data is there\n";
zend_test_io_provider_install();
zend_test_io_send($b, "hello", 1000);
var_dump(zend_test_io_recv($a, 100, 1000)['data']);
var_dump(zend_test_io_provider_stats()['log']);

echo "-- provider, syscall first: a read that would block reaches it\n";
stream_set_blocking($a, false);
zend_test_io_provider_answer('recv', 'timeout');
$r = zend_test_io_recv($a, 100, 20);
var_dump($r['ret'], $r['errno_name']);
$s = zend_test_io_provider_stats();
var_dump($s['log'], $s['last']['recv']['stream']);
stream_set_blocking($a, true);

echo "-- provider asking for the ops first (direct data)\n";
zend_test_io_provider_uninstall();
zend_test_io_provider_install(F_DIRECT_DATA);
zend_test_io_provider_answer('recv', 'data');
zend_test_io_provider_answer('send', 'data');
$r = zend_test_io_recv($a, 100, 1000);
var_dump($r['ret'], $r['data']);
var_dump(zend_test_io_send($b, "abc", 1000)['ret']);
// Nothing was written for real
var_dump(zend_test_io_poll($a, 1, 0)['ret']);
var_dump(zend_test_io_provider_stats()['log']);

echo "-- regular files: only with the files capability\n";
$f = tmpfile();
fwrite($f, "file contents");
rewind($f);
zend_test_io_provider_uninstall();
zend_test_io_provider_install(F_DIRECT_DATA);
zend_test_io_provider_answer('read', 'data');
zend_test_io_provider_answer('write', 'data');
$r = zend_test_io_read($f, 4, 1000);
var_dump($r['ret'], $r['data'], zend_test_io_provider_stats()['log']);
zend_test_io_provider_uninstall();
zend_test_io_provider_install(F_FILES);
zend_test_io_provider_answer('read', 'data');
zend_test_io_provider_answer('write', 'data');
$r = zend_test_io_read($f, 4, 1000);
var_dump($r['ret'], $r['data']);
var_dump(zend_test_io_write($f, "abcdef", 1000)['ret']);
var_dump(zend_test_io_provider_stats()['log']);
zend_test_io_provider_uninstall();

echo "-- an answer that cannot be right is an Error\n";
zend_test_io_provider_install(F_DIRECT_DATA);
zend_test_io_provider_answer('recv', 'done', 1000);
try {
    zend_test_io_recv($a, 10, 1000);
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
zend_test_io_provider_answer('recv', 'done', 0, 104 /* an errno the caller gets back */);
var_dump(zend_test_io_recv($a, 10, 1000)['ret']);
zend_test_io_provider_answer('recv', 'timeout');
$r = zend_test_io_recv($a, 10, 1000);
var_dump($r['ret'], $r['errno_name']);
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- no provider
int(5)
int(5)
string(5) "hello"
int(5)
int(5)
string(5) "world"
-- provider, syscall first: nothing reaches it while the data is there
string(5) "hello"
array(0) {
}
-- provider, syscall first: a read that would block reaches it
int(-1)
string(9) "ETIMEDOUT"
array(1) {
  [0]=>
  string(4) "recv"
}
bool(true)
-- provider asking for the ops first (direct data)
int(8)
string(8) "provider"
int(3)
int(0)
array(3) {
  [0]=>
  string(4) "recv"
  [1]=>
  string(4) "send"
  [2]=>
  string(4) "poll"
}
-- regular files: only with the files capability
int(4)
string(4) "file"
array(0) {
}
int(4)
string(4) "prov"
int(6)
array(2) {
  [0]=>
  string(4) "read"
  [1]=>
  string(5) "write"
}
-- an answer that cannot be right is an Error
The IO provider completed an operation with an invalid result
int(-1)
int(-1)
string(9) "ETIMEDOUT"
