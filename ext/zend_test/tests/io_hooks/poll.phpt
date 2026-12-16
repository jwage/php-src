--TEST--
IO hooks: Poll times out with ETIMEDOUT in the core and reaches the provider with one
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
// Events (PHP_POLL_*)
const R = 1;
const W = 2;

echo "-- no provider\n";
$r = zend_test_io_poll($a, R, 50);
var_dump($r['ret'], $r['errno_name'], $r['elapsed_ms'] >= 45);
$r = zend_test_io_poll($a, R, 0);
var_dump($r['ret'], $r['errno_name']);
$r = zend_test_io_poll($a, W, -1);
var_dump($r['ret'] & W, $r['errno_name']);
fwrite($b, "x");
$r = zend_test_io_poll($a, R, -1);
var_dump($r['ret'] & R, $r['errno_name']);

echo "-- provider answering Unsupported\n";
zend_test_io_provider_install();
$r = zend_test_io_poll($a, R, 0);
var_dump($r['ret'] & R);
fread($a, 1);
$r = zend_test_io_poll($a, R, 50);
var_dump($r['ret'], $r['errno_name'], $r['elapsed_ms'] >= 45);
$s = zend_test_io_provider_stats();
var_dump($s['calls']['poll'], $s['log']);
$l = $s['last']['poll'];
var_dump($l['events'] === R, $l['stream'], $l['nonblocking'], $l['infinite']);

echo "-- provider completing it\n";
zend_test_io_provider_answer('poll', 'done', W);
$r = zend_test_io_poll($a, R | W, 5000);
var_dump($r['ret'], $r['elapsed_ms'] < 1000);
zend_test_io_provider_answer('poll', 'done', 0);
// Done with no events means all the events asked
$r = zend_test_io_poll($a, R | W, 5000);
var_dump($r['ret']);
zend_test_io_provider_answer('poll', 'timeout');
$r = zend_test_io_poll($a, R, 5000);
var_dump($r['ret'], $r['errno_name']);
zend_test_io_provider_answer('poll', 'done', 0, 5 /* EIO */);
$r = zend_test_io_poll($a, R, 5000);
var_dump($r['ret'], $r['errno_name']);
zend_test_io_provider_answer('poll', 'interrupted');
$r = zend_test_io_poll($a, R, 5000);
var_dump($r['ret'], $r['errno_name']);
zend_test_io_provider_answer('poll', 'cancelled');
$r = zend_test_io_poll($a, R, 5000);
var_dump($r['ret'], $r['errno_name']);

echo "-- the stream is not left frozen\n";
zend_test_io_provider_answer('poll', 'throw');
try {
    zend_test_io_poll($a, R, 5000);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
var_dump(fwrite($a, "ok"), fread($b, 2));
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- no provider
int(0)
string(9) "ETIMEDOUT"
bool(true)
int(0)
string(9) "ETIMEDOUT"
int(2)
string(0) ""
int(1)
string(0) ""
-- provider answering Unsupported
int(1)
int(0)
string(9) "ETIMEDOUT"
bool(true)
int(2)
array(2) {
  [0]=>
  string(4) "poll"
  [1]=>
  string(4) "poll"
}
bool(true)
bool(true)
bool(false)
bool(false)
-- provider completing it
int(2)
bool(true)
int(3)
int(0)
string(9) "ETIMEDOUT"
int(-1)
string(3) "EIO"
int(-1)
string(5) "EINTR"
int(-1)
string(9) "ECANCELED"
-- the stream is not left frozen
zend_test IO provider cancelled the operation
int(2)
string(2) "ok"
