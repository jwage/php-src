--TEST--
A blocking send on a full unix datagram socket waits for room through the provider and does not spin
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Linux') die('skip needs the Linux unix datagram poll behaviour');
?>
--FILE--
<?php
$dir = sys_get_temp_dir();
$recv = $dir . '/io_hooks_sendto_recv.' . getmypid() . '.sock';
@unlink($recv);

/* The receiver is another process, which reads nothing for a second */
$child = proc_open([PHP_BINARY, '-n', '-r', '
    $s = stream_socket_server("udg://' . $recv . '", $e, $m, STREAM_SERVER_BIND);
    echo "ready\n";
    usleep(1000000);
    while (($d = stream_socket_recvfrom($s, 65536)) !== false && $d !== "last") { }
    echo "drained\n";
'], [1 => ['pipe', 'w']], $pipes);
fgets($pipes[1]);

/* Connected: PHP cannot address an unconnected unix datagram socket, the case where poll() reports
 * room that is not there (the backoff of the send covers it) */
$sender = stream_socket_client("udg://$recv");

/* fill the receiver's queue without blocking */
stream_set_blocking($sender, false);
$n = 0;
while (@stream_socket_sendto($sender, str_repeat('x', 1024)) > 0 && $n < 100000) {
    $n++;
}
stream_set_blocking($sender, true);

zend_test_io_provider_install();
$t = microtime(true);
$r = stream_socket_sendto($sender, 'last');
$took = microtime(true) - $t;
var_dump($r);
var_dump($took >= 0.5);
$calls = zend_test_io_provider_stats()['calls'];
/* spinning would be hundreds of thousands of waits in this time */
var_dump($calls['poll'] + $calls['timer'] < 2000, $calls['poll'] >= 1);
zend_test_io_provider_uninstall();

stream_get_contents($pipes[1]);
proc_close($child);
@unlink($recv);
?>
--EXPECT--
int(4)
bool(true)
bool(true)
bool(true)
