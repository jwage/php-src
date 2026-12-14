--TEST--
socket_accept() and socket_connect() under an IO hooks provider are operations of it
--EXTENSIONS--
sockets
zend_test
pcntl
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no fork on Windows");
?>
--FILE--
<?php

function calls(): array {
    return array_filter(zend_test_io_provider_stats()['calls']);
}

zend_test_io_provider_install();

$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener);
socket_getsockname($listener, $addr, $port);

// accept waits for the listener to be readable, through the provider
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    $c = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    socket_connect($c, '127.0.0.1', $port);
    usleep(300000);
    exit(0);
}
$start = hrtime(true);
$server = socket_accept($listener);
var_dump($server instanceof Socket, (hrtime(true) - $start) / 1e6 >= 140);
var_dump(array_keys(calls()));
pcntl_waitpid($pid, $status);

// SO_RCVTIMEO ends the wait for a connection with EAGAIN, without a warning
socket_set_option($listener, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 100000]);
$start = hrtime(true);
var_dump(socket_accept($listener), (hrtime(true) - $start) / 1e6 >= 95);
var_dump(socket_last_error($listener) === SOCKET_EAGAIN);

// connect is a Connect op of the provider, on a socket that stays blocking afterwards
zend_test_io_provider_reset();
$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
var_dump(socket_connect($client, '127.0.0.1', $port));
var_dump(calls()['connect'] ?? 0);
$server = socket_accept($listener);
var_dump($server instanceof Socket);
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_write($server, "late");
    exit(0);
}
$start = hrtime(true);
var_dump(socket_read($client, 10), (hrtime(true) - $start) / 1e6 >= 140);
pcntl_waitpid($pid, $status);

// A refused connection reports the error of the blocking call
$tmp = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($tmp, '127.0.0.1', 0);
socket_getsockname($tmp, $addr, $closed_port);
socket_close($tmp);
$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
var_dump(@socket_connect($client, '127.0.0.1', $closed_port));
var_dump(socket_last_error($client) === SOCKET_ECONNREFUSED);

// A large SO_SNDTIMEO is not a timeout of zero
$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_set_option($client, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 3000000, 'usec' => 0]);
var_dump(socket_connect($client, '127.0.0.1', $port));

zend_test_io_provider_uninstall();
?>
--EXPECT--
bool(true)
bool(true)
array(1) {
  [0]=>
  string(4) "poll"
}
bool(false)
bool(true)
bool(true)
bool(true)
int(1)
bool(true)
string(4) "late"
bool(true)
bool(false)
bool(true)
bool(true)
