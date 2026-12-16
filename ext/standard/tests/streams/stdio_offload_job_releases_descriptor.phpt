--TEST--
An offloaded write works on a dup() of the descriptor, which is closed whatever happens to the job
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
if (!is_writable(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null')) die("skip the character device is not writable");
?>
--FILE--
<?php
// the open character devices among the descriptors below 64, which leaves out the pipes of the
// helper pool and the script file: php://fd/N dup()s N, and fails when it is not open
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

// a character device that is not seekable (/dev/null is on Linux, /dev/urandom is not; macOS
// refuses to write to /dev/urandom) and not a FIFO: its writes run on a helper thread when the request can yield
$f = fopen(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null', 'w');
stream_set_write_buffer($f, 0);
zend_test_ioa_provider_install();
// the first offloaded job also creates the pipe that the pool keeps for later
fwrite($f, 'x');
$open = count(fds());

register_shutdown_function(function () use ($open, $f) {
    // whichever way the job ended, the descriptor it held is closed
    var_dump(count(fds()) === $open);
    usleep(600000);
    var_dump(count(fds()) === $open);
    zend_test_ioa_provider_uninstall();
    echo "shutdown\n";
});

echo "-- a write that is collected\n";
$polls = zend_test_ioa_stats()['polls'];
var_dump(fwrite($f, "abc"));
var_dump(zend_test_ioa_stats()['polls'] > $polls);
var_dump(count(fds()) === $open);

echo "-- the wait is cancelled after the job has finished: abandoned on the caller's thread\n";
zend_test_ioa_cancel_once();
fwrite($f, "def");
echo "not reached\n";
?>
--EXPECT--
-- a write that is collected
int(3)
bool(true)
bool(true)
-- the wait is cancelled after the job has finished: abandoned on the caller's thread
bool(true)
bool(true)
shutdown
