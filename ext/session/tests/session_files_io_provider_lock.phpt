--TEST--
The files session handler waits for the session lock through the IO provider, and gives up cleanly when the wait is cancelled
--EXTENSIONS--
session
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--INI--
session.save_handler=files
session.gc_probability=0
session.use_cookies=0
session.cache_limiter=
output_buffering=0
--FILE--
<?php
ob_start();
$dir = __DIR__ . '/session_files_io_provider_lock';
@mkdir($dir);
session_save_path($dir);
$id = 'iolock' . getmypid();
$file = "$dir/sess_$id";
touch($file);

function hold(string $file, int $ms) {
    $code = '$f = fopen($argv[1], "r+"); flock($f, LOCK_EX); echo "locked\n"; usleep($argv[2] * 1000);';
    $p = proc_open([PHP_BINARY, '-n', '-r', $code, $file, (string) $ms], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    return $p;
}

echo "-- no provider\n";
$p = hold($file, 300);
session_id($id);
$start = microtime(true);
var_dump(session_start());
var_dump(microtime(true) - $start > 0.2);
session_write_close();
proc_close($p);

echo "-- a provider that can yield\n";
zend_test_ioa_provider_install();
$p = hold($file, 300);
session_id($id);
$start = microtime(true);
var_dump(session_start());
var_dump(microtime(true) - $start > 0.2);
var_dump(zend_test_ioa_stats()['timers'] > 3);
session_write_close();
proc_close($p);

echo "-- a cancelled wait does not read the session without its lock\n";
$p = hold($file, 600);
register_shutdown_function(function () use ($p, $dir, $file) {
    var_dump(session_status() === PHP_SESSION_NONE);
    zend_test_ioa_provider_uninstall();
    proc_terminate($p);
    proc_close($p);
    unlink($file);
    rmdir($dir);
    echo "shutdown\n";
});
session_id($id);
zend_test_ioa_cancel_once();
session_start();
echo "not reached\n";
?>
--EXPECT--
-- no provider
bool(true)
bool(true)
-- a provider that can yield
bool(true)
bool(true)
bool(true)
-- a cancelled wait does not read the session without its lock
bool(true)
shutdown
