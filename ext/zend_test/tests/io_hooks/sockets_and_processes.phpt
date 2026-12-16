--TEST--
IO hooks: Accept, Connect, WaitPid, Fsync and Any reach the provider
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (!function_exists('proc_open')) die('skip no proc_open');
?>
--FILE--
<?php
// Capabilities of the provider (PHP_IO_HOOKS_F_*)
const F_FILES = 1;
const F_DIRECT_DATA = 2;
const F_DIRECT_ACCEPT = 4;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

echo "-- Connect and Accept in the core\n";
$r = zend_test_io_connect('127.0.0.1', $port, 1000);
var_dump($r['ret']);
$r = zend_test_io_accept($server, 1000);
var_dump($r['ret'] >= 0);

echo "-- a connect the provider is asked to wait for\n";
zend_test_io_provider_install(F_DIRECT_DATA | F_DIRECT_ACCEPT);
zend_test_io_provider_answer('connect', 'ready');
$r = zend_test_io_connect('127.0.0.1', $port, 1000);
var_dump($r['ret']);
zend_test_io_provider_answer('accept', 'ready');
$r = zend_test_io_accept($server, 1000);
var_dump($r['ret'] >= 0);
$s = zend_test_io_provider_stats();
var_dump($s['log']);
zend_test_io_provider_uninstall();

echo "-- WaitPid\n";
// The child waits for its stdin to close, so it is still alive, and not yet
// collected by proc_get_status(), when the wait starts: a child that exits at
// once may be reaped by proc_get_status() under load, and the wait then has
// nothing left to wait for (ECHILD).
$spawn = function (string $cmd) {
    $p = proc_open("cat >/dev/null; $cmd", [0 => ['pipe', 'r']], $pipes);
    return [$p, proc_get_status($p)['pid'], $pipes[0]];
};
[$p, $pid, $in] = $spawn('exit 7');
fclose($in);
$r = zend_test_io_waitpid($pid, 0, -1);
var_dump($r['ret'] === $pid, $r['exit_code']);
proc_close($p);

zend_test_io_provider_install();
[$p, $pid, $in] = $spawn('exit 3');
fclose($in);
$r = zend_test_io_waitpid($pid, 0, -1);
var_dump($r['ret'] === $pid, $r['exit_code']);
var_dump(zend_test_io_provider_stats()['log']);
proc_close($p);
// The provider reports the child as done; the core collects it
zend_test_io_provider_answer('waitpid', 'fake');
[$p, $pid, $in] = $spawn('exit 0');
fclose($in);
$r = zend_test_io_waitpid($pid, 0, -1);
var_dump($r['ret'] === $pid);
proc_close($p);
// Non-blocking asks never wait for the provider
[$p, $pid, $in] = $spawn('exit 0');
$n = zend_test_io_provider_stats()['calls']['waitpid'];
$r = zend_test_io_waitpid($pid, WNOHANG, 0);
var_dump($r['ret'], zend_test_io_provider_stats()['calls']['waitpid'] === $n);
fclose($in);
proc_close($p);
zend_test_io_provider_uninstall();

echo "-- Fsync\n";
$f = tmpfile();
fwrite($f, "x");
var_dump(zend_test_io_fsync($f)['ret']);
zend_test_io_provider_install(F_FILES);
zend_test_io_provider_answer('fsync', 'done', 0);
var_dump(zend_test_io_fsync($f)['ret']);
var_dump(zend_test_io_provider_stats()['log']);
zend_test_io_provider_uninstall();

echo "-- Any\n";
[$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
[$c, $d] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
// Events (PHP_POLL_*)
const R = 1;
$r = zend_test_io_any([$a, $c], R, 30);
var_dump(count($r['results']), $r['results'][0]['index'] === $r['timer_index']);
fwrite($d, "x");
$r = zend_test_io_any([$a, $c], R, 1000);
var_dump(count($r['results']), $r['results'][0]['index'], $r['results'][0]['res'] & R);
zend_test_io_provider_install();
$r = zend_test_io_any([$a, $c], R, 1000);
var_dump($r['results'][0]['index'], $r['results'][0]['res'] & R);
var_dump(zend_test_io_provider_stats()['log']);
zend_test_io_provider_answer('any', 'done');
$r = zend_test_io_any([$a, $c], R, 1000);
var_dump(count($r['results']), $r['results'][0]['index'], $r['results'][0]['status']);
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- Connect and Accept in the core
int(0)
bool(true)
-- a connect the provider is asked to wait for
int(0)
bool(true)
array(2) {
  [0]=>
  string(7) "connect"
  [1]=>
  string(6) "accept"
}
-- WaitPid
bool(true)
int(7)
bool(true)
int(3)
array(1) {
  [0]=>
  string(7) "waitpid"
}
bool(true)
int(0)
bool(true)
-- Fsync
int(0)
int(0)
array(1) {
  [0]=>
  string(5) "fsync"
}
-- Any
int(1)
bool(true)
int(1)
int(1)
int(1)
int(1)
int(1)
array(1) {
  [0]=>
  string(3) "any"
}
int(1)
int(0)
int(0)
