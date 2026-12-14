--TEST--
Pipe reads and writes wait through the IO provider, never in a blocking read() or write()
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die('skip no POSIX pipes');
?>
--FILE--
<?php
$dir = sys_get_temp_dir();
$out = $dir . '/io_hooks_pipe_waits.out';
@unlink($out);

zend_test_io_provider_install();
$calls = fn() => zend_test_io_provider_stats()['calls'];

/* read: the child prints after a pause, the read waits as a Poll operation */
$p = proc_open(['sh', '-c', 'sleep 0.4; echo piped'], [1 => ['pipe', 'w']], $pipes);
$t = microtime(true);
var_dump(fgets($pipes[1]), microtime(true) - $t >= 0.3, $calls()['poll'] >= 1);
var_dump(zend_test_io_provider_stats()['last']['poll']['events'] === ZEND_TEST_IO_POLL_READ);
proc_close($p);

/* a provider that wakes up without readiness does not make the read block: it asks again */
zend_test_io_provider_reset();
zend_test_io_provider_answer('poll', 'ready');
$p = proc_open(['sh', '-c', 'sleep 0.4; echo late'], [1 => ['pipe', 'w']], $pipes);
var_dump(fgets($pipes[1]), $calls()['poll'] > 1);
proc_close($p);
zend_test_io_provider_answer('poll', 'unsupported');

/* write: the reader starts late, the write waits for the pipe to take it, as Poll operations on
 * writability, and all of it arrives */
zend_test_io_provider_reset();
$data = random_bytes(1024 * 1024);
$reader = proc_open(['sh', '-c', 'sleep 0.5; cat > "$0"', $out], [0 => ['pipe', 'r']], $pipes);
$t = microtime(true);
var_dump(fwrite($pipes[0], $data) === strlen($data), microtime(true) - $t >= 0.3);
$s = zend_test_io_provider_stats();
var_dump($s['calls']['poll'] >= 1, $s['last']['poll']['events'] === ZEND_TEST_IO_POLL_WRITE);
fclose($pipes[0]);
proc_close($reader);
var_dump(file_get_contents($out) === $data);

/* a non-blocking pipe is not waited for: the caller polls */
zend_test_io_provider_reset();
$full = proc_open(['sleep', '2'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes2);
stream_set_blocking($pipes2[1], false);
var_dump(fread($pipes2[1], 10));
stream_set_blocking($pipes2[0], false);
$n = 0;
for ($i = 0; $i < 64; $i++) {
    $w = fwrite($pipes2[0], str_repeat('x', 65536));
    if ($w === 0 || $w === false) {
        break;
    }
    $n += $w;
}
var_dump($n > 0 && $n < 64 * 65536, $calls()['poll']);
proc_terminate($full);
proc_close($full);

/* cancelled: the exception, no notice, no blocking call afterwards */
zend_test_io_provider_answer('poll', 'throw');
$p = proc_open(['sleep', '2'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes3);
try {
    fread($pipes3[1], 10);
} catch (Exception $e) {
    echo $e->getMessage(), "\n";
}
proc_terminate($p);
proc_close($p);
zend_test_io_provider_uninstall();
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/io_hooks_pipe_waits.out');
?>
--EXPECT--
string(6) "piped
"
bool(true)
bool(true)
bool(true)
string(5) "late
"
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
string(0) ""
bool(true)
int(0)
zend_test IO provider cancelled the operation
