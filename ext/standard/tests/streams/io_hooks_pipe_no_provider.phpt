--TEST--
Pipes without an IO provider are read and written as before
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die('skip no POSIX pipes');
?>
--FILE--
<?php
$out = sys_get_temp_dir() . '/io_hooks_pipe_no_provider.out';
@unlink($out);
var_dump(zend_test_io_provider_active());

$p = proc_open(['sh', '-c', 'sleep 0.3; echo piped'], [1 => ['pipe', 'w']], $pipes);
$t = microtime(true);
var_dump(fgets($pipes[1]), microtime(true) - $t >= 0.25);
proc_close($p);

$data = random_bytes(512 * 1024);
$reader = proc_open(['sh', '-c', 'sleep 0.3; cat > "$0"', $out], [0 => ['pipe', 'r']], $pipes);
$t = microtime(true);
var_dump(fwrite($pipes[0], $data) === strlen($data), microtime(true) - $t >= 0.25);
fclose($pipes[0]);
proc_close($reader);
var_dump(file_get_contents($out) === $data);

zend_test_io_provider_install();
var_dump(array_sum(zend_test_io_provider_stats()['calls']));
zend_test_io_provider_uninstall();
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/io_hooks_pipe_no_provider.out');
?>
--EXPECT--
bool(false)
string(6) "piped
"
bool(true)
bool(true)
bool(true)
bool(true)
int(0)
