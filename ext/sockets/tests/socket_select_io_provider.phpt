--TEST--
socket_select() waits through an Any of Poll members and a Timer with a provider, and is unchanged without one
--EXTENSIONS--
sockets
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (PHP_OS_FAMILY === 'Windows') die('skip no provider select on Windows');
?>
--FILE--
<?php

function ms(int|float $since): float { return (hrtime(true) - $since) / 1e6; }
function any_ops(): int { return zend_test_io_provider_active() ? zend_test_io_provider_stats()['calls']['any'] : 0; }

function pair(): array {
    $pair = [];
    socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
    return $pair;
}

function scenario(): void {
    [$a, $b] = pair();
    [$c, $d] = pair();
    $except = null;

    // nothing ready: the whole timeout, the sets emptied
    $read = [$a, $c];
    $write = null;
    $start = hrtime(true);
    var_dump(socket_select($read, $write, $except, 0, 200000));
    var_dump(ms($start) >= 195, $read);

    // a timeout of zero polls once, and never waits
    $read = [$a, $c];
    var_dump(socket_select($read, $write, $except, 0));

    // only what is ready is left in the sets
    socket_write($d, "x");
    $read = [$a, $c];
    $write = [$b];
    var_dump(socket_select($read, $write, $except, 5));
    var_dump($read === [1 => $c], $write === [$b]);

    // a socket in the read and the write set counts for both
    socket_write($a, "y");
    $read = [$b];
    $write = [$b];
    var_dump(socket_select($read, $write, $except, 5));
    var_dump($read === [$b], $write === [$b]);
}

echo "No provider\n";
scenario();
var_dump(any_ops());

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
scenario();
// the select that waited reached the provider as an Any, the others were answered by the syscall
var_dump(any_ops());

[$a, $b] = pair();
$write = null;
$except = null;

echo "A provider that wakes early with nothing ready\n";
zend_test_io_provider_answer('any', 'timeout');
$before = any_ops();
$read = [$a];
$start = hrtime(true);
var_dump(socket_select($read, $write, $except, 0, 200000));
var_dump(ms($start) >= 195, $read, any_ops() - $before > 1);

echo "An interrupted wait\n";
zend_test_io_provider_answer('any', 'interrupted');
$read = [$a];
var_dump(@socket_select($read, $write, $except, 5));
var_dump(socket_last_error() == SOCKET_EINTR);

echo "A cancelled wait\n";
zend_test_io_provider_answer('any', 'throw');
$read = [$a];
try {
    socket_select($read, $write, $except, 5);
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECT--
No provider
int(0)
bool(true)
array(0) {
}
int(0)
int(2)
bool(true)
bool(true)
int(2)
bool(true)
bool(true)
int(0)
A provider that leaves the wait to the core
int(0)
bool(true)
array(0) {
}
int(0)
int(2)
bool(true)
bool(true)
int(2)
bool(true)
bool(true)
int(1)
A provider that wakes early with nothing ready
int(0)
bool(true)
array(0) {
}
bool(true)
An interrupted wait
bool(false)
bool(true)
A cancelled wait
Exception: zend_test IO provider cancelled the operation
