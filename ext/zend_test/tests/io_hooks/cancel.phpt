--TEST--
IO hooks: a provider cancels with an exception and FAILURE, the stream stays usable
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
// Capabilities of the provider (PHP_IO_HOOKS_F_*)
const F_FILES = 1;
const F_DIRECT_DATA = 2;
const F_DIRECT_ACCEPT = 4;

[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
zend_test_io_provider_install(F_DIRECT_DATA);

foreach (['poll' => fn() => zend_test_io_poll($a, 1, -1),
          'recv' => fn() => zend_test_io_recv($a, 10, -1),
          'send' => fn() => zend_test_io_send($a, "x", -1),
          'timer' => fn() => zend_test_io_sleep(-1),
          'getnameinfo' => fn() => zend_test_io_getnameinfo('127.0.0.1', -1),
          'any' => fn() => zend_test_io_any([$a], 1, -1)] as $op => $call) {
    zend_test_io_provider_answer($op, 'throw');
    try {
        $call();
        echo "$op: no exception\n";
    } catch (Exception $e) {
        echo "$op: ", $e->getMessage(), "\n";
    }
    zend_test_io_provider_answer($op, 'unsupported');
}

// The streams were thawed: ordinary use works, and so does the next op
var_dump(fwrite($a, "abc"), fread($b, 3));
var_dump(zend_test_io_poll($b, 2, 0)['ret']);

// A provider that completes the op as Cancelled, with no exception, is a failure like any other errno
zend_test_io_provider_answer('poll', 'cancelled');
$r = zend_test_io_poll($b, 1, 100);
var_dump($r['ret'], $r['errno_name']);
zend_test_io_provider_uninstall();
?>
--EXPECT--
poll: zend_test IO provider cancelled the operation
recv: zend_test IO provider cancelled the operation
send: zend_test IO provider cancelled the operation
timer: zend_test IO provider cancelled the operation
getnameinfo: zend_test IO provider cancelled the operation
any: zend_test IO provider cancelled the operation
int(3)
string(3) "abc"
int(2)
int(-1)
string(9) "ECANCELED"
