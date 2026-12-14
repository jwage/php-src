--TEST--
IO hooks: waiting for a process that is not a child fails with ECHILD at once, as without a provider
--EXTENSIONS--
pcntl
posix
--SKIPIF--
<?php
if (!Io\Poll\Backend::Auto->supportsProcessHandles()) die("skip no process handle source");
if (!function_exists('shell_exec')) die("skip no shell_exec");
?>
--FILE--
<?php
include __DIR__ . '/context-provider.inc';

// A child that was collected already, and a process that is not ours to collect
$pid = pcntl_fork();
if ($pid === 0) {
    exit(3);
}
while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
    usleep(1000);
}
var_dump(pcntl_wexitstatus($status));
$other = (int) shell_exec('sleep 3 >/dev/null 2>&1 & echo $!');

$provider = new ContextProvider();
\Io\Hooks\set_hooks($provider);

$done = false;
$provider->spawn(function () use ($pid, $other, &$done) {
    foreach (['collected' => $pid, 'not a child' => $other] as $what => $p) {
        var_dump(pcntl_waitpid($p, $status));
        var_dump(pcntl_get_last_error() === PCNTL_ECHILD);
    }
    $done = true;
});
// Without the fix the wait on the other process lasts until it exits; this ends the test
$provider->spawn(function () use (&$done) {
    usleep(1000000);
    if (!$done) {
        echo "still waiting\n";
        exit(1);
    }
});
$provider->loop();
\Io\Hooks\set_hooks(null);
posix_kill($other, SIGKILL);
?>
--EXPECT--
int(3)
int(-1)
bool(true)
int(-1)
bool(true)
