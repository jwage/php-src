--TEST--
A socket wait the provider cancels fails the call with the exception pending, once and without a warning
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
zend_test_io_provider_install();
zend_test_io_provider_answer('poll', 'throw');

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_timeout($a, 5);

/* read: no read() follows the cancelled wait, no warning */
try {
    fread($a, 10);
    echo "not reached\n";
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
var_dump(zend_test_io_provider_stats()['calls']['poll']);

/* the stream is not left in use: with the provider gone the same stream reads */
zend_test_io_provider_uninstall();
fwrite($b, 'ok');
var_dump(fread($a, 10));
zend_test_io_provider_install();
zend_test_io_provider_answer('poll', 'throw');

/* accept */
$server = stream_socket_server('tcp://127.0.0.1:0');
$name = stream_socket_get_name($server, false);
try {
    stream_socket_accept($server, 5);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}

/* write to a full socket */
$server2 = stream_socket_server('tcp://127.0.0.1:0');
$name2 = stream_socket_get_name($server2, false);
zend_test_io_provider_answer('poll', 'unsupported');
$client = stream_socket_client("tcp://$name2", $errno, $errstr, 2);
$conn = stream_socket_accept($server2, 2);
zend_test_io_provider_answer('poll', 'throw');
try {
    fwrite($conn, str_repeat('x', 64 * 1024 * 1024));
    echo "not reached\n";
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}

/* a UDP receive */
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
try {
    stream_socket_recvfrom($udp, 100);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}

/* connect: the Connect operation is cancelled */
zend_test_io_provider_answer('connect', 'throw');
try {
    stream_socket_client("tcp://$name", $errno, $errstr, 2);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECT--
zend_test IO provider cancelled the operation
int(1)
string(2) "ok"
zend_test IO provider cancelled the operation
zend_test IO provider cancelled the operation
zend_test IO provider cancelled the operation
zend_test IO provider cancelled the operation
