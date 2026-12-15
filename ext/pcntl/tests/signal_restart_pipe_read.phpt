--TEST--
Blocking reads from pipes are restarted after signal handlers ran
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
// pcntl_signal() clears SA_RESTART, so read() on a pipe returns EINTR when a
// signal arrives. With the default restart_syscalls=true the read must be
// restarted after the handler ran, rather than failing or ending the stream.
$count = 0;
pcntl_signal(SIGUSR1, function () use (&$count) { $count++; });

$proc = proc_open(['cat'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
[$in, $out] = $pipes;

$parent = posix_getpid();
$pid = pcntl_fork();
if ($pid === 0) {
    // Two signals, so that a single retry would not be enough
    usleep(200_000);
    posix_kill($parent, SIGUSR1);
    usleep(200_000);
    posix_kill($parent, SIGUSR1);
    usleep(200_000);
    fwrite($in, "hello\n");
    fflush($in);
    exit(0);
}

var_dump(fgets($out));
var_dump(feof($out));
var_dump($count);

pcntl_waitpid($pid, $status);
fclose($in);
fclose($out);
proc_close($proc);
?>
--EXPECT--
string(6) "hello
"
bool(false)
int(2)
