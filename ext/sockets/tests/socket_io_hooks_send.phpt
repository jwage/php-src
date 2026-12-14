--TEST--
Sending on a blocking socket under an IO hooks provider waits for room through it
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

// A stream socket takes all the data: the sender waits for the reader to make room
$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;
$size = 1024 * 1024;
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    $got = 0;
    while ($got < $size) {
        $got += strlen(socket_read($reader, 65536));
    }
    exit($got === $size ? 0 : 1);
}
$start = hrtime(true);
var_dump(socket_send($writer, str_repeat('x', $size), $size, 0));
var_dump((hrtime(true) - $start) / 1e6 >= 140);
var_dump(isset(calls()['poll']));
pcntl_waitpid($pid, $status);
var_dump(pcntl_wexitstatus($status));

// socket_write() likewise
zend_test_io_provider_reset();
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    $got = 0;
    while ($got < $size) {
        $got += strlen(socket_read($reader, 65536));
    }
    exit($got === $size ? 0 : 1);
}
var_dump(socket_write($writer, str_repeat('y', $size)));
var_dump(isset(calls()['poll']));
pcntl_waitpid($pid, $status);
var_dump(pcntl_wexitstatus($status));

// SO_SNDTIMEO ends the wait with EAGAIN, and what was sent is the result
$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;
socket_set_option($writer, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 0, 'usec' => 150000]);
$start = hrtime(true);
$sent = socket_send($writer, str_repeat('z', 8 * 1024 * 1024), 8 * 1024 * 1024, 0);
var_dump($sent > 0 && $sent < 8 * 1024 * 1024);
var_dump((hrtime(true) - $start) / 1e6 >= 145);
var_dump(socket_last_error($writer) === 0 || socket_last_error($writer) === SOCKET_EAGAIN);

// Nothing sent: the error of the blocking call
$start = hrtime(true);
var_dump(socket_send($writer, 'more', 4, 0));
var_dump(socket_last_error($writer) === SOCKET_EAGAIN, (hrtime(true) - $start) / 1e6 >= 145);

// A provider that answers a timeout before the deadline woke up early: not the timeout
zend_test_io_provider_answer('poll', 'timeout');
$start = hrtime(true);
var_dump(socket_send($writer, 'more', 4, 0));
var_dump((hrtime(true) - $start) / 1e6 >= 145);

zend_test_io_provider_uninstall();
?>
--EXPECT--
int(1048576)
bool(true)
bool(true)
int(0)
int(1048576)
bool(true)
int(0)
bool(true)
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
