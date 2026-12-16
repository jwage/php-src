--TEST--
A provider that returns early from a socket wait is a wakeup, not a timeout, and not readiness
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
zend_test_io_provider_install();

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_timeout($a, 0, 300000);

/* The provider answers Timeout at once, long before the stream's timeout */
zend_test_io_provider_answer('poll', 'timeout');
$t = microtime(true);
var_dump(fread($a, 10));
$took = microtime(true) - $t;
var_dump($took >= 0.25, $took < 3);
var_dump(stream_get_meta_data($a)['timed_out']);
var_dump(zend_test_io_provider_stats()['calls']['poll'] > 1);

/* It answers Ready without anything to read: no blocking read follows, the wait goes on */
zend_test_io_provider_reset();
zend_test_io_provider_answer('poll', 'ready');
$t = microtime(true);
var_dump(fread($a, 10));
$took = microtime(true) - $t;
var_dump($took >= 0.25, $took < 3);
var_dump(stream_get_meta_data($a)['timed_out']);
var_dump(zend_test_io_provider_stats()['calls']['poll'] > 1);

/* The data that arrives meanwhile is read once there is some */
zend_test_io_provider_reset();
$sender = proc_open([PHP_BINARY, '-n', '-r', 'usleep(100000);'], [], $p);
stream_set_timeout($a, 2);
fwrite($b, 'late');
var_dump(fread($a, 10));

/* accept: the same for a listening socket */
zend_test_io_provider_reset();
zend_test_io_provider_answer('poll', 'ready');
$server = stream_socket_server('tcp://127.0.0.1:0');
$t = microtime(true);
var_dump(@stream_socket_accept($server, 0.3));
var_dump(microtime(true) - $t >= 0.25);
proc_close($sender);

zend_test_io_provider_uninstall();
?>
--EXPECT--
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
string(4) "late"
bool(false)
bool(true)
