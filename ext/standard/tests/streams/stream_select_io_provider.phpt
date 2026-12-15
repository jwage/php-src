--TEST--
stream_select() waits through an Any of Poll members and a Timer with a provider, and is unchanged without one
--EXTENSIONS--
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

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
[$c, $d] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

function scenario(): void {
    global $a, $b, $c, $d;
    $except = null;

    // nothing ready: the whole timeout, the sets emptied
    $read = [$a, $c];
    $write = null;
    $start = hrtime(true);
    var_dump(stream_select($read, $write, $except, 0, 200000));
    var_dump(ms($start) >= 195, $read);

    // a timeout of zero polls once, and never waits
    $read = [$a, $c];
    var_dump(stream_select($read, $write, $except, 0));

    // only what is ready is left in the sets, each counted for its set
    fwrite($d, "x");
    $read = [$a, $c];
    $write = [$b];
    var_dump(stream_select($read, $write, $except, 5));
    var_dump($read === [1 => $c], $write === [$b]);
    fread($c, 1);

    // a stream in the read and the write set counts for both
    fwrite($a, "y");
    $read = [$b];
    $write = [$b];
    var_dump(stream_select($read, $write, $except, 5));
    var_dump($read === [$b], $write === [$b]);
    fread($b, 1);
}

echo "No provider\n";
scenario();
var_dump(any_ops());

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
scenario();
// the select that waited reached the provider as an Any, the others were answered by the syscall
var_dump(any_ops());

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$except = null;
$write = null;

echo "A provider that wakes early with nothing ready\n";
zend_test_io_provider_answer('any', 'timeout');
$before = any_ops();
$read = [$a, $c];
$start = hrtime(true);
var_dump(stream_select($read, $write, $except, 0, 200000));
var_dump(ms($start) >= 195, $read, any_ops() - $before > 1);

echo "A provider that reports a member ready\n";
zend_test_io_provider_answer('any', 'ready');
$read = [$a, $c];
var_dump(stream_select($read, $write, $except, 5));
var_dump($read === [$a]);

echo "An interrupted wait\n";
zend_test_io_provider_answer('any', 'interrupted');
$read = [$a, $c];
var_dump(@stream_select($read, $write, $except, 5));
var_dump(error_get_last()['message'] ?? null);
$read = [$a, $c];
set_error_handler(function ($no, $str) { echo "warning: $str\n"; return true; });
stream_select($read, $write, $except, 5);
restore_error_handler();

echo "A cancelled wait\n";
zend_test_io_provider_answer('any', 'throw');
$read = [$a, $c];
try {
    stream_select($read, $write, $except, 5);
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECTF--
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
A provider that reports a member ready
int(1)
bool(true)
An interrupted wait
bool(false)
string(%d) "stream_select(): Unable to select [4]: Interrupted system call (max_fd=%d)"
warning: stream_select(): Unable to select [4]: Interrupted system call (max_fd=%d)
A cancelled wait
Exception: zend_test IO provider cancelled the operation
