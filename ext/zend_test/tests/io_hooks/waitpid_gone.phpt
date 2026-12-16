--TEST--
IO hooks: a wait for a child that somebody collected already ends at once with ECHILD
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (!function_exists('proc_open')) die('skip no proc_open');
?>
--FILE--
<?php
$p = proc_open('cat >/dev/null; exit 5', [0 => ['pipe', 'r']], $pipes);
$pid = proc_get_status($p)['pid'];
fclose($pipes[0]);

// collected by the first wait, in the core
$r = zend_test_io_waitpid($pid, 0, -1);
var_dump($r['ret'] === $pid, $r['exit_code']);

// with a provider there is nothing left to watch and nothing to park for
zend_test_io_provider_install();
$r = zend_test_io_waitpid($pid, 0, -1);
var_dump($r['ret'], $r['errno_name']);
var_dump(zend_test_io_provider_stats()['calls']['waitpid']);
zend_test_io_provider_uninstall();
proc_close($p);
?>
--EXPECT--
bool(true)
int(5)
int(-1)
string(6) "ECHILD"
int(0)
