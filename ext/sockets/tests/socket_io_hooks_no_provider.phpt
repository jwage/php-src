--TEST--
Without an IO hooks provider the socket calls are the plain blocking ones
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

// Nothing is installed: no operation reaches a provider that was installed and removed
zend_test_io_provider_install();
zend_test_io_provider_uninstall();
var_dump(zend_test_io_provider_active());

$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;

// A blocking read blocks until the data comes
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_send($writer, "late", 4, 0);
    usleep(100000);
    socket_send($writer, "world\nrest", 10, 0);
    exit(0);
}
$start = hrtime(true);
var_dump(socket_recv($reader, $buf, 10, 0), $buf);
var_dump((hrtime(true) - $start) / 1e6 >= 140);
// the line read blocks too, and ends at the newline
var_dump(socket_read($reader, 20, PHP_NORMAL_READ));
pcntl_waitpid($pid, $status);
var_dump(socket_read($reader, 20));

// SO_RCVTIMEO ends a blocking read with EAGAIN
socket_set_option($reader, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 100000]);
$start = hrtime(true);
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL));
var_dump(socket_last_error($reader) === SOCKET_EAGAIN, (hrtime(true) - $start) / 1e6 >= 95);

// connect, accept and a lookup are plain calls and leave the socket blocking
$listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($listener, '127.0.0.1', 0);
socket_listen($listener);
socket_getsockname($listener, $addr, $port);
$client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
var_dump(socket_connect($client, '127.0.0.1', $port));
$server = socket_accept($listener);
var_dump($server instanceof Socket);
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_write($server, "x");
    exit(0);
}
$start = hrtime(true);
var_dump(socket_read($client, 1), (hrtime(true) - $start) / 1e6 >= 140);
pcntl_waitpid($pid, $status);
var_dump(count(socket_addrinfo_lookup('127.0.0.1', null, ['ai_socktype' => SOCK_STREAM])) > 0);

$calls = zend_test_io_provider_stats()['calls'];
var_dump(array_sum($calls));
?>
--EXPECT--
bool(false)
int(4)
string(4) "late"
bool(true)
string(6) "world
"
string(4) "rest"
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
string(1) "x"
bool(true)
bool(true)
int(0)
