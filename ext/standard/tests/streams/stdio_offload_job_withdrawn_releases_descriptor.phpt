--TEST--
An offloaded write that no helper thread took when the wait is cancelled closes its dup() of the descriptor
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
if (!is_writable(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null')) die("skip the character device is not writable");
?>
--FILE--
<?php
function fds(): array {
    $open = [];
    for ($i = 0; $i < 64; $i++) {
        $h = @fopen("php://fd/$i", 'r');
        if ($h) {
            if ((fstat($h)['mode'] & 0170000) === 0020000) {
                $open[] = $i;
            }
            fclose($h);
        }
    }
    return $open;
}

$f = fopen(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null', 'w');
stream_set_write_buffer($f, 0);

zend_test_ioa_provider_install();
// the pool keeps the notification pipes of finished jobs: have five ready, so that no
// pipe is created later and the descriptors can be counted
zend_test_offload_occupy(5, 50);
usleep(300000);
// every helper thread is busy, so the write stays queued until the wait is cancelled
zend_test_offload_occupy(4, 300);
$open = count(fds());
$polls = zend_test_ioa_stats()['polls'];

register_shutdown_function(function () use ($open, $polls) {
    // the write was handed over: the request waited for it
    var_dump(zend_test_ioa_stats()['polls'] > $polls);
    var_dump(count(fds()) === $open);
    usleep(500000);
    var_dump(count(fds()) === $open);
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

zend_test_ioa_cancel_once();
fwrite($f, "abc");
echo "not reached\n";
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
shutdown
