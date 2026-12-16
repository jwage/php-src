--TEST--
Under a provider that can yield, a pipe is waited for through the provider (Poll), a regular file and a device keep working
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die('skip no POSIX pipes');
if (!function_exists('zend_test_ioa_provider_install')) die('skip no IO hooks additions');
?>
--FILE--
<?php
$dir = sys_get_temp_dir();
$out = $dir . '/io_hooks_pipe_with_offload_provider.out';
@unlink($out);

var_dump(zend_test_ioa_provider_install());
var_dump(zend_test_ioa_can_yield());
$polls = fn() => zend_test_ioa_stats()['polls'];

echo "-- a pipe read waits through the provider, not on a helper thread\n";
$p = proc_open(['sh', '-c', 'sleep 0.3; echo piped'], [1 => ['pipe', 'w']], $pipes);
$before = $polls();
var_dump(fgets($pipes[1]), $polls() > $before);
proc_close($p);

echo "-- a pipe write to a late reader waits through the provider\n";
$data = random_bytes(1024 * 1024);
$reader = proc_open(['sh', '-c', 'sleep 0.3; cat > "$0"', $out], [0 => ['pipe', 'r']], $pipes);
$before = $polls();
var_dump(fwrite($pipes[0], $data) === strlen($data), $polls() > $before);
fclose($pipes[0]);
proc_close($reader);
var_dump(file_get_contents($out) === $data);

echo "-- a regular file and a device\n";
file_put_contents($out, "file data");
var_dump(file_get_contents($out));
$f = fopen('/dev/null', 'w');
var_dump(fwrite($f, 'x'));
fclose($f);

zend_test_ioa_provider_uninstall();
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/io_hooks_pipe_with_offload_provider.out');
?>
--EXPECT--
bool(true)
bool(true)
-- a pipe read waits through the provider, not on a helper thread
string(6) "piped
"
bool(true)
-- a pipe write to a late reader waits through the provider
bool(true)
bool(true)
bool(true)
-- a regular file and a device
string(9) "file data"
int(1)
