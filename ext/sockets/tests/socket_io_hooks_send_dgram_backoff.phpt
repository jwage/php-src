--TEST--
Sending a datagram to a full receiver under an IO hooks provider pauses instead of spinning
--EXTENSIONS--
sockets
zend_test
--SKIPIF--
<?php
// The full receiver is made with Linux's unix datagram socket buffer limits
if (PHP_OS !== 'Linux') die("skip Linux only");
?>
--FILE--
<?php

zend_test_io_provider_install();

$dir = sys_get_temp_dir() . '/io_hooks_dgram_' . getmypid();
@mkdir($dir);
$path = "$dir/receiver.sock";
$receiver = socket_create(AF_UNIX, SOCK_DGRAM, 0);
socket_bind($receiver, $path);
// make the receiver's queue small, then fill it
socket_set_option($receiver, SOL_SOCKET, SO_RCVBUF, 4096);

$sender = socket_create(AF_UNIX, SOCK_DGRAM, 0);
socket_set_nonblock($sender);
$n = 0;
while (@socket_sendto($sender, str_repeat('d', 1024), 1024, 0, $path) > 0 && $n < 10000) {
    $n++;
}
socket_set_block($sender);
socket_set_option($sender, SOL_SOCKET, SO_SNDTIMEO, ['sec' => 0, 'usec' => 300000]);
// Whether the kernel reports a datagram socket with a full receiver writable differs between
// kernels, so what the provider is asked is the same everywhere: it always answers that the socket
// is writable. Every attempt is then a poll and a failed send, followed by a pause of a growing
// length (1, 2, 4 ... 32 ms): some tens of rounds in 300 ms, not a spin
zend_test_io_provider_reset();
zend_test_io_provider_answer('poll', 'ready');

$start = hrtime(true);
var_dump(socket_sendto($sender, 'more', 4, 0, $path));
$elapsed = (hrtime(true) - $start) / 1e6;
var_dump($elapsed >= 290);
var_dump(socket_last_error($sender) === SOCKET_EAGAIN);

$calls = zend_test_io_provider_stats()['calls'];
var_dump($calls['poll'] <= $calls['timer'] + 2, $calls['timer'] >= 5 && $calls['timer'] <= 30);
if (!($calls['timer'] >= 5 && $calls['timer'] <= 30)) {
    // what a failing run needs to be understood: the provider's counts and the time the call took
    echo json_encode(['calls' => $calls, 'elapsed_ms' => $elapsed]), "\n";
}

// The pauses are the provider's: a cancelled one fails the call
zend_test_io_provider_reset();
zend_test_io_provider_answer('poll', 'ready');
zend_test_io_provider_answer('timer', 'throw');
try {
    var_dump(socket_sendto($sender, 'more', 4, 0, $path));
    echo "no exception: ", socket_strerror(socket_last_error($sender)), "\n";
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}

zend_test_io_provider_uninstall();
@unlink($path);
@rmdir($dir);
?>
--EXPECT--
bool(false)
bool(true)
bool(true)
bool(true)
bool(true)
zend_test IO provider cancelled the operation
