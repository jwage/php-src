--TEST--
A socket call that the IO hooks provider cancels fails at once with the exception pending
--EXTENSIONS--
sockets
zend_test
pcntl
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks on Windows sockets");
?>
--FILE--
<?php

// The provider cancels its caller with an exception. The call returns at once, raises no warning
// of its own and does not call back into PHP (the error handler never runs) or wait again.
set_error_handler(function ($no, $str) { echo "HANDLER: $str\n"; return true; });

function attempt(string $name, string $op, callable $call): void {
    zend_test_io_provider_reset();
    zend_test_io_provider_answer($op, 'throw');
    try {
        $call();
        echo "$name: no exception\n";
    } catch (Exception $e) {
        echo "$name: ", $e->getMessage(), "\n";
    }
    $calls = array_filter(zend_test_io_provider_stats()['calls']);
    // the op that cancelled it was the only one
    echo "  ", implode(',', array_map(fn($k, $v) => "$k=$v", array_keys($calls), $calls)), "\n";
    zend_test_io_provider_reset();
}

zend_test_io_provider_install();

$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$a, $b] = $pair;

attempt('recv', 'recv', function () use ($a) { $r = socket_recv($a, $buf, 10, 0); var_dump($buf ?? 'unset'); });
attempt('recv waitall', 'recv', function () use ($a) { socket_recv($a, $buf, 10, MSG_WAITALL); });
attempt('read', 'recv', function () use ($a) { socket_read($a, 10); });
attempt('normal read', 'recv', function () use ($a) { socket_read($a, 10, PHP_NORMAL_READ); });
attempt('recvmsg', 'poll', function () use ($a) {
    $m = ['name' => [], 'buffer_size' => 10, 'controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1)];
    socket_recvmsg($a, $m, 0);
});

$dgram = [];
socket_create_pair(AF_UNIX, SOCK_DGRAM, 0, $dgram);
attempt('recvfrom', 'poll', function () use ($dgram) { socket_recvfrom($dgram[0], $buf, 10, 0, $name); });

$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener);
socket_getsockname($listener, $addr, $port);
attempt('accept', 'poll', function () use ($listener) { socket_accept($listener); });

$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
attempt('connect', 'connect', function () use ($client, $port) { socket_connect($client, '127.0.0.1', $port); });
$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
attempt('connect to address info', 'connect', function () use ($port) {
    $info = socket_addrinfo_lookup('127.0.0.1', (string) $port, ['ai_socktype' => SOCK_STREAM]);
    socket_addrinfo_connect($info[0]);
});

// A full buffer: the write waits for room
socket_set_nonblock($a);
while (@socket_send($a, str_repeat('x', 65536), 65536, 0) > 0);
socket_set_block($a);
attempt('send', 'poll', function () use ($a) { socket_send($a, 'more', 4, 0); });
attempt('write', 'poll', function () use ($a) { socket_write($a, 'more'); });
attempt('sendmsg', 'poll', function () use ($a) {
    socket_sendmsg($a, ['iov' => ['more']], 0);
});

// Lookups
attempt('addrinfo lookup', 'getaddrinfo', function () {
    socket_addrinfo_lookup('provider-cancel.invalid');
});
$s6 = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
attempt('connect to a name', 'getaddrinfo', function () use ($s6) {
    socket_connect($s6, 'provider-cancel.invalid', 80);
});

zend_test_io_provider_uninstall();
echo "done\n";
?>
--EXPECT--
recv: zend_test IO provider cancelled the operation
  recv=1
recv waitall: zend_test IO provider cancelled the operation
  recv=1
read: zend_test IO provider cancelled the operation
  recv=1
normal read: zend_test IO provider cancelled the operation
  recv=1
recvmsg: zend_test IO provider cancelled the operation
  poll=1
recvfrom: zend_test IO provider cancelled the operation
  poll=1
accept: zend_test IO provider cancelled the operation
  poll=1
connect: zend_test IO provider cancelled the operation
  connect=1
connect to address info: zend_test IO provider cancelled the operation
  connect=1
send: zend_test IO provider cancelled the operation
  poll=1
write: zend_test IO provider cancelled the operation
  poll=1
sendmsg: zend_test IO provider cancelled the operation
  poll=1
addrinfo lookup: zend_test IO provider cancelled the operation
  getaddrinfo=1
connect to a name: zend_test IO provider cancelled the operation
  getaddrinfo=1
done
