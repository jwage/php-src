--TEST--
socket_recv() with MSG_WAITALL under an IO hooks provider waits through it, and honours SO_RCVTIMEO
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

function counts(): string {
    $calls = zend_test_io_provider_stats()['calls'];
    return implode(',', array_keys(array_filter($calls)));
}

zend_test_io_provider_install();

$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;

socket_send($writer, "hello", 5, 0);
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_send($writer, "world", 5, 0);
    exit(0);
}

// The second half comes later: the wait for it is an operation of the provider (the core
// answers it as the provider does not), the thread is not left in the kernel's recv()
$start = hrtime(true);
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL), $buf);
var_dump((hrtime(true) - $start) / 1e6 >= 140);
var_dump(counts());
pcntl_waitpid($pid, $status);

// What came before SO_RCVTIMEO expired is the result
socket_send($writer, "abc", 3, 0);
socket_set_option($reader, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 200000]);
$start = hrtime(true);
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL), $buf);
var_dump((hrtime(true) - $start) / 1e6 >= 195);

// and nothing at all is an error
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL), $buf);
var_dump(socket_last_error($reader) === SOCKET_EAGAIN);

// A stream that has ended returns what there is
socket_send($writer, "xy", 2, 0);
socket_close($writer);
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL), $buf);
var_dump(socket_recv($reader, $buf, 10, MSG_WAITALL), $buf);

// A provider that answers a timeout before the deadline woke up early: the wait goes on until
// SO_RCVTIMEO, it is not the timeout
$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;
socket_set_option($reader, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 150000]);
zend_test_io_provider_answer('recv', 'timeout');
zend_test_io_provider_answer('poll', 'timeout');
$start = hrtime(true);
var_dump(socket_recv($reader, $buf, 10, 0));
var_dump((hrtime(true) - $start) / 1e6 >= 145);
var_dump(socket_last_error($reader) === SOCKET_EAGAIN);

zend_test_io_provider_uninstall();
?>
--EXPECT--
int(10)
string(10) "helloworld"
bool(true)
string(4) "recv"
int(3)
string(3) "abc"
bool(true)
bool(false)
NULL
bool(true)
int(2)
string(2) "xy"
int(0)
NULL
bool(false)
bool(true)
bool(true)
