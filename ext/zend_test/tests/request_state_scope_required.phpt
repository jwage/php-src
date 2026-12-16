--TEST--
Request context: an entry that does not say whose state it is (its scope) is refused when its module starts
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (!extension_loaded('zend_test')) die('skip zend_test not loaded');
?>
--FILE--
<?php

/* A new php process loads zend_test with the INI switch that makes it register an entry
 * without .scope; the registry must stop it, in a release build as well as in a debug build
 * (it used to be an assertion that is compiled out of a release build). */
$args = [PHP_BINARY, '-n'];
$dir = ini_get('extension_dir');
$file = (PHP_OS_FAMILY === 'Windows' ? 'php_zend_test.' : 'zend_test.') . PHP_SHLIB_SUFFIX;
if (file_exists("$dir/$file")) {
    array_push($args, '-d', "extension_dir=$dir", '-d', 'extension=zend_test');
}
array_push($args, '-d', 'zend_test.register_entry_without_scope=1', '-r', 'echo "started\n";');

/* The process stops half way through its startup, which a sanitizer build reports as leaks: a long
 * report that would hide the message (and, with the two streams in two pipes, block on the one
 * that is not read). So it does not look for leaks, and both streams go to one pipe. */
$sanitizer = getenv('ASAN_OPTIONS');
putenv('ASAN_OPTIONS=' . ($sanitizer ? "$sanitizer:" : '') . 'detect_leaks=0');
$process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
$out = stream_get_contents($pipes[1]);
$status = proc_close($process);
putenv($sanitizer === false ? 'ASAN_OPTIONS' : "ASAN_OPTIONS=$sanitizer");

var_dump($status !== 0);
var_dump(str_contains($out, 'started'));
var_dump(str_contains($out, 'Request state "zend_test.unscoped" has no scope'));
?>
--EXPECT--
bool(true)
bool(false)
bool(true)
