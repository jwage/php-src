--TEST--
Blocking writes to pipes are restarted after signal handlers ran
--EXTENSIONS--
pcntl
posix
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip not for Windows");
if (!function_exists('pcntl_fork')) die("skip pcntl_fork() not available");
if (!@proc_open(['cat'], [], $pipes)) die("skip cat is not available");
?>
--FILE--
<?php
$count = 0;
pcntl_signal(SIGUSR1, function () use (&$count) { $count++; });

$proc = proc_open(['sh', '-c', 'sleep 1; cat >/dev/null'], [0 => ['pipe', 'r']], $pipes);
[$in] = $pipes;
stream_set_blocking($in, true);

$parent = posix_getpid();
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(300_000);
    posix_kill($parent, SIGUSR1);
    usleep(300_000);
    posix_kill($parent, SIGUSR1);
    exit(0);
}

// Larger than the pipe buffer: write() blocks until the reader starts
$data = str_repeat('x', 1 << 20);
var_dump(fwrite($in, $data) === strlen($data));
var_dump($count);

pcntl_waitpid($pid, $status);
fclose($in);
proc_close($proc);
?>
--EXPECT--
bool(true)
int(2)
