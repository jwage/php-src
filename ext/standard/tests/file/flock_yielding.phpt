--TEST--
flock() waits through the IO provider while another process holds the lock, and blocks as before without one
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
$path = __DIR__ . '/flock_yielding.lock';
touch($path);

// a process that holds the lock for a while
function hold(string $path, int $ms) {
    $code = '$f = fopen($argv[1], "r"); flock($f, LOCK_EX); echo "locked\n"; usleep($argv[2] * 1000);';
    $p = proc_open([PHP_BINARY, '-n', '-r', $code, $path, (string) $ms], [1 => ['pipe', 'w']], $pipes);
    var_dump(fgets($pipes[1]));
    return [$p, $pipes];
}

echo "-- no provider: the plain blocking flock\n";
[$p, $pipes] = hold($path, 300);
$f = fopen($path, 'r');
$start = microtime(true);
var_dump(flock($f, LOCK_EX));
var_dump(microtime(true) - $start > 0.2);
flock($f, LOCK_UN);
proc_close($p);

echo "-- a provider that can yield: the wait is a series of timer waits\n";
zend_test_ioa_provider_install();
[$p, $pipes] = hold($path, 300);
$start = microtime(true);
var_dump(flock($f, LOCK_EX));
var_dump(microtime(true) - $start > 0.2);
var_dump(zend_test_ioa_stats()['timers'] > 3);
flock($f, LOCK_UN);
proc_close($p);

echo "-- LOCK_NB and LOCK_UN do not wait\n";
[$p, $pipes] = hold($path, 300);
var_dump(flock($f, LOCK_EX | LOCK_NB, $wouldblock), $wouldblock);
var_dump(flock($f, LOCK_UN));
proc_close($p);

echo "-- a provider that cannot yield: the plain flock again\n";
zend_test_ioa_set_yield(false);
$timers = zend_test_ioa_stats()['timers'];
[$p, $pipes] = hold($path, 200);
var_dump(flock($f, LOCK_EX));
var_dump(zend_test_ioa_stats()['timers'] === $timers);
flock($f, LOCK_UN);
proc_close($p);
zend_test_ioa_set_yield(true);

echo "-- a cancelled wait is not a lock\n";
[$p, $pipes] = hold($path, 600);
register_shutdown_function(function () use ($p, $path, $f) {
    // nothing was locked, and no warning, no blocking flock
    var_dump(flock($f, LOCK_EX | LOCK_NB));
    zend_test_ioa_provider_uninstall();
    proc_terminate($p);
    proc_close($p);
    unlink($path);
    echo "shutdown\n";
});
zend_test_ioa_cancel_once();
flock($f, LOCK_EX);
echo "not reached\n";
?>
--EXPECT--
-- no provider: the plain blocking flock
string(7) "locked
"
bool(true)
bool(true)
-- a provider that can yield: the wait is a series of timer waits
string(7) "locked
"
bool(true)
bool(true)
bool(true)
-- LOCK_NB and LOCK_UN do not wait
string(7) "locked
"
bool(false)
int(1)
bool(true)
-- a provider that cannot yield: the plain flock again
string(7) "locked
"
bool(true)
bool(true)
-- a cancelled wait is not a lock
string(7) "locked
"
bool(false)
shutdown
