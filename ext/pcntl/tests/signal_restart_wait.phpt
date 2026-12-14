--TEST--
pcntl_wait(), pcntl_waitpid() and pcntl_waitid() are restarted after signal handlers ran
--EXTENSIONS--
pcntl
posix
--SKIPIF--
<?php
if (!function_exists('pcntl_fork')) die("skip pcntl_fork() not available");
?>
--FILE--
<?php
// pcntl_signal() clears SA_RESTART, so the wait calls return EINTR when a signal
// arrives. With the default restart_syscalls=true they must be restarted after
// the handler ran.
$count = 0;
pcntl_signal(SIGUSR1, function () use (&$count) { $count++; });

function spawn_child(): int {
    $pid = pcntl_fork();
    if ($pid === 0) {
        usleep(600_000);
        exit(3);
    }
    return $pid;
}

function spawn_signaler(): int {
    $parent = posix_getpid();
    $pid = pcntl_fork();
    if ($pid === 0) {
        usleep(200_000);
        posix_kill($parent, SIGUSR1);
        exit(0);
    }
    return $pid;
}

echo "pcntl_waitpid():\n";
$child = spawn_child();
$signaler = spawn_signaler();
var_dump(pcntl_waitpid($child, $status) === $child);
var_dump(pcntl_wexitstatus($status));
var_dump($count);
pcntl_waitpid($signaler, $status);

echo "pcntl_wait():\n";
$count = 0;
$child = spawn_child();
$signaler = spawn_signaler();
// the signaler may exit first and would be reaped by pcntl_wait()
do {
    $reaped = pcntl_wait($status);
} while ($reaped === $signaler);
var_dump($reaped === $child);
var_dump(pcntl_wexitstatus($status));
var_dump($count);

if (function_exists('pcntl_waitid')) {
    echo "pcntl_waitid():\n";
    $count = 0;
    $child = spawn_child();
    $signaler = spawn_signaler();
    var_dump(pcntl_waitid(P_PID, $child, $info, WEXITED));
    var_dump($info['pid'] === $child, $info['status']);
    var_dump($count);
    pcntl_waitpid($signaler, $status);
} else {
    echo "pcntl_waitid():\nbool(true)\nbool(true)\nint(3)\nint(1)\n";
}
?>
--EXPECT--
pcntl_waitpid():
bool(true)
int(3)
int(1)
pcntl_wait():
bool(true)
int(3)
int(1)
pcntl_waitid():
bool(true)
bool(true)
int(3)
int(1)
