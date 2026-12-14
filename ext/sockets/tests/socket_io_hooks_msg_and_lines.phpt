--TEST--
socket_recvmsg(), socket_sendmsg() and PHP_NORMAL_READ under an IO hooks provider wait through it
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

function show($s): void { var_dump(is_string($s) ? addcslashes($s, "\r\n") : $s); }

zend_test_io_provider_install();

$pair = [];
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
[$reader, $writer] = $pair;

// recvmsg: the wait is a Poll op of the provider, the data is the syscall's
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_sendmsg($writer, ['iov' => ['hello ']], 0);
    usleep(150000);
    socket_sendmsg($writer, ['iov' => ['wo']], 0);
    usleep(150000);
    socket_sendmsg($writer, ['iov' => ['rld']], 0);
    exit(0);
}
$m = ['name' => [], 'buffer_size' => 6, 'controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1)];
$start = hrtime(true);
var_dump(socket_recvmsg($reader, $m, 0), $m['iov'][0]);
var_dump((hrtime(true) - $start) / 1e6 >= 140);
var_dump(array_keys(calls()));

// MSG_WAITALL on a stream socket waits for the whole vector
$m = ['name' => [], 'buffer_size' => 5, 'controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1)];
var_dump(socket_recvmsg($reader, $m, MSG_WAITALL), $m['iov'][0]);
pcntl_waitpid($pid, $status);

// SO_RCVTIMEO ends the wait with EAGAIN
socket_set_option($reader, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 100000]);
$start = hrtime(true);
$m = ['name' => [], 'buffer_size' => 11, 'controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1)];
var_dump(@socket_recvmsg($reader, $m, 0));
var_dump(socket_last_error($reader) === SOCKET_EAGAIN, (hrtime(true) - $start) / 1e6 >= 95);
socket_set_option($reader, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 0, 'usec' => 0]);

// PHP_NORMAL_READ takes a line, in chunks and not a byte at a time
zend_test_io_provider_reset();
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(150000);
    socket_write($writer, "first line\nsecond");
    usleep(150000);
    socket_write($writer, " line\r\nthird");
    exit(0);
}
show(socket_read($reader, 100, PHP_NORMAL_READ));
show(socket_read($reader, 100, PHP_NORMAL_READ));
show(socket_read($reader, 100, PHP_NORMAL_READ));
// the length ends a line that has not ended
show(socket_read($reader, 3, PHP_NORMAL_READ));
pcntl_waitpid($pid, $status);
$c = calls();
// a few waits for data that comes late, not an operation for each of the 40 bytes
var_dump(array_sum($c) <= 10);
// what the line did not take is still there
var_dump(socket_read($reader, 100));

// the end of the stream
socket_close($writer);
show(@socket_read($reader, 100, PHP_NORMAL_READ));
var_dump(socket_last_error($reader) === SOCKET_ECONNRESET);

zend_test_io_provider_uninstall();
?>
--EXPECT--
int(6)
string(6) "hello "
bool(true)
array(1) {
  [0]=>
  string(4) "poll"
}
int(5)
string(5) "world"
bool(false)
bool(true)
bool(true)
string(12) "first line\n"
string(13) "second line\r"
string(2) "\n"
string(3) "thi"
bool(true)
string(2) "rd"
bool(false)
bool(true)
