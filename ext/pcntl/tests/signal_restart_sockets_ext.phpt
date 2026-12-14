--TEST--
Blocking ext/sockets calls are restarted after signal handlers ran
--EXTENSIONS--
pcntl
posix
sockets
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip not for Windows");
if (!function_exists('pcntl_fork')) die("skip pcntl_fork() not available");
?>
--FILE--
<?php
// pcntl_signal() clears SA_RESTART, so blocking socket calls return EINTR when a
// signal arrives. With the default restart_syscalls=true they must be restarted
// after the handler ran.
$count = 0;
pcntl_signal(SIGUSR1, function () use (&$count) { $count++; });

/* Runs $action in the child after sending two signals to the parent */
function in_child(callable $action): int {
    $parent = posix_getpid();
    $pid = pcntl_fork();
    if ($pid === 0) {
        usleep(200_000);
        posix_kill($parent, SIGUSR1);
        usleep(200_000);
        posix_kill($parent, SIGUSR1);
        usleep(200_000);
        $action();
        exit(0);
    }
    return $pid;
}

echo "socket_accept():\n";
$server = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($server, '127.0.0.1', 0);
socket_listen($server);
socket_getsockname($server, $address, $port);
$pid = in_child(function () use ($port) {
    $client = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    socket_connect($client, '127.0.0.1', $port);
});
$conn = socket_accept($server);
var_dump($conn instanceof Socket);
var_dump($count);
pcntl_waitpid($pid, $status);

echo "socket_read():\n";
$count = 0;
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
$pid = in_child(function () use ($pair) {
    socket_write($pair[1], "data");
});
var_dump(socket_read($pair[0], 4));
var_dump($count);
pcntl_waitpid($pid, $status);

echo "socket_recv():\n";
$count = 0;
$pid = in_child(function () use ($pair) {
    socket_write($pair[1], "data");
});
var_dump(socket_recv($pair[0], $buf, 4, 0), $buf);
var_dump($count);
pcntl_waitpid($pid, $status);
?>
--EXPECT--
socket_accept():
bool(true)
int(2)
socket_read():
string(4) "data"
int(2)
socket_recv():
int(4)
string(4) "data"
int(2)
