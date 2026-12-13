--TEST--
Writing to a pipe while requests interleave waits for the pipe, not on a helper thread
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Linux') die('skip needs /proc');
if (!function_exists('zend_test_io_wait_handler')) die('skip needs the IO wait handler of zend_test');
if (!is_dir('/proc/self/task')) die('skip needs /proc/self/task');
?>
--FILE--
<?php

/* With an IO wait handler installed the child of a pipe that does not read would
 * hold a helper thread in write() for as long as it does not read, and four of
 * them use up the pool. The write has to wait in the handler instead: the number
 * of threads of the process stays what it was. A second process counts them while
 * the write waits, the reader starts reading after a second. */
function threads(): int
{
    return count(scandir('/proc/self/task')) - 2;
}

$dir = sys_get_temp_dir();
$out = $dir . '/pipe_write_holds_no_helper_thread.out';
$seen = $dir . '/pipe_write_holds_no_helper_thread.seen';
@unlink($out);
@unlink($seen);

zend_test_io_wait_handler(10);

$data = random_bytes(1024 * 1024);
$before = threads();

$observer = proc_open(['sh', '-c', 'sleep 0.4; ls /proc/' . getmypid() . '/task | wc -l > "$0"', $seen], [], $p1);
$reader = proc_open(['sh', '-c', 'sleep 1; cat > "$0"', $out], [0 => ['pipe', 'r']], $pipes);

$start = microtime(true);
$written = fwrite($pipes[0], $data);
$took = microtime(true) - $start;
fclose($pipes[0]);
proc_close($reader);
proc_close($observer);

var_dump($written === strlen($data));
echo "the write waited for the reader: ", $took > 0.7 ? 'yes' : "no ($took)", "\n";
echo "all of it arrived: ", file_get_contents($out) === $data ? 'yes' : 'no', "\n";
echo "threads while the write waited: ", (int) file_get_contents($seen) - $before, " more\n";

/* a pipe that is non-blocking is not waited for, the caller polls */
$full = proc_open(['sleep', '2'], [0 => ['pipe', 'r']], $pipes2);
stream_set_blocking($pipes2[0], false);
$start = microtime(true);
$n = 0;
for ($i = 0; $i < 64; $i++) {
    $w = fwrite($pipes2[0], str_repeat('x', 65536));
    if ($w === 0 || $w === false) {
        break;
    }
    $n += $w;
}
echo "non-blocking write returned at once: ", microtime(true) - $start < 1 ? 'yes' : 'no', "\n";
echo "it stopped when the pipe was full: ", $n > 0 && $n < 64 * 65536 ? 'yes' : 'no', "\n";
proc_terminate($full);
proc_close($full);

zend_test_io_wait_handler(null);
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/pipe_write_holds_no_helper_thread.out');
@unlink(sys_get_temp_dir() . '/pipe_write_holds_no_helper_thread.seen');
?>
--EXPECT--
bool(true)
the write waited for the reader: yes
all of it arrived: yes
threads while the write waited: 0 more
non-blocking write returned at once: yes
it stopped when the pipe was full: yes
