--TEST--
Socket stream waits go through the IO provider: read, accept, connect, write, recvfrom
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
zend_test_io_provider_install();
$calls = fn() => zend_test_io_provider_stats()['calls'];

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

/* data already there: no wait, no operation */
fwrite($b, "ready");
var_dump(fread($a, 10), $calls()['poll']);

/* a quiet socket: the read waits as a Poll operation and times out at its deadline */
stream_set_timeout($a, 0, 200000);
$t = microtime(true);
var_dump(fread($a, 10));
var_dump(microtime(true) - $t >= 0.15, stream_get_meta_data($a)['timed_out'], $calls()['poll']);
$s = zend_test_io_provider_stats();
var_dump($s['last']['poll']['events'] === 1 /* PHP_POLL_READ */);

/* accept */
zend_test_io_provider_reset();
$server = stream_socket_server('tcp://127.0.0.1:0');
$name = stream_socket_get_name($server, false);
var_dump(@stream_socket_accept($server, 0.2), $calls()['poll']);

/* connect: a Connect operation, and the connection works */
zend_test_io_provider_reset();
$client = stream_socket_client("tcp://$name", $errno, $errstr, 2);
var_dump(is_resource($client), $calls()['connect']);
$conn = stream_socket_accept($server, 2);
var_dump(is_resource($conn));

/* a write that finds the socket full waits for room with a Poll operation (writable) */
$reader = proc_open([PHP_BINARY, '-n', '-r',
    '$c = stream_socket_client("tcp://' . $name . '"); usleep(500000); $n = 0; while (!feof($c)) { $n += strlen((string) fread($c, 65536)); } echo $n;'],
    [1 => ['pipe', 'w']], $pipes);
$peer_conn = stream_socket_accept($server, 5);
zend_test_io_provider_reset();
$payload = str_repeat('x', 32 * 1024 * 1024);
var_dump(fwrite($peer_conn, $payload) === strlen($payload));
$s = zend_test_io_provider_stats();
var_dump($s['calls']['poll'] >= 1, $s['last']['poll']['events'] === 2 /* PHP_POLL_WRITE */);
fclose($peer_conn);
var_dump((int) stream_get_contents($pipes[1]) === strlen($payload));
proc_close($reader);

/* recvfrom on a quiet UDP socket waits for the datagram */
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
$uname = stream_socket_get_name($udp, false);
$sender = proc_open([PHP_BINARY, '-n', '-r', 'usleep(300000); $s = stream_socket_client("udp://' . $uname . '"); fwrite($s, "datagram");'], [], $p2);
zend_test_io_provider_reset();
$data = stream_socket_recvfrom($udp, 100, 0, $peer);
var_dump($data, $calls()['poll'] >= 1);
proc_close($sender);

zend_test_io_provider_uninstall();
?>
--EXPECT--
string(5) "ready"
int(0)
bool(false)
bool(true)
bool(true)
int(1)
bool(true)
bool(false)
int(1)
bool(true)
int(1)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
string(8) "datagram"
bool(true)
