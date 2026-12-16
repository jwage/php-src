--TEST--
Socket streams without an IO provider block and time out as before
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
/* Nothing here installs a provider: the reads and writes wait in the kernel, the waits do not reach
 * any provider, and a timeout is a timeout. A provider installed afterwards sees nothing of it. */
var_dump(zend_test_io_provider_active());

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_timeout($a, 0, 300000);
$t = microtime(true);
var_dump(fread($a, 10));
$took = microtime(true) - $t;
var_dump($took >= 0.25 && $took < 2);
var_dump(stream_get_meta_data($a)['timed_out']);

fwrite($b, "hello");
var_dump(fread($a, 10));

// a pipe: the read waits for the child
$p = proc_open(['sh', '-c', 'sleep 0.3; echo piped'], [1 => ['pipe', 'w']], $pipes);
var_dump(fgets($pipes[1]));
proc_close($p);

// a server: accept times out
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$name = stream_socket_get_name($server, false);
var_dump(@stream_socket_accept($server, 0.2));
$client = stream_socket_client("tcp://$name", $errno, $errstr, 2);
$conn = stream_socket_accept($server, 2);
fwrite($client, "x");
var_dump(fread($conn, 1));

// a provider installed only now has seen nothing
zend_test_io_provider_install();
$calls = zend_test_io_provider_stats()['calls'];
var_dump(array_sum($calls));
zend_test_io_provider_uninstall();
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
bool(true)
string(5) "hello"
string(6) "piped
"
bool(false)
string(1) "x"
int(0)
