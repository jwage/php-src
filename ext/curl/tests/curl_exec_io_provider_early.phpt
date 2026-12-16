--TEST--
curl_exec() waits again when the provider returns before a socket is ready, and stops when the provider cancels it
--EXTENSIONS--
curl
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (PHP_OS_FAMILY === 'Windows') die('skip no IO hooks provider on Windows');
?>
--FILE--
<?php
// A server (a child process) that takes the connection and never answers
$code = <<<'CODE'
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
$client = stream_socket_accept($server, 30);
sleep(5);
CODE;
$process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
$address = trim(fgets($pipes[1]));

function any_ops(): int { return zend_test_io_provider_stats()['calls']['any']; }

zend_test_io_provider_install();
// Never ready, each wait over at once: libcurl's own timeout of 500ms ends the transfer, not a wake-up
zend_test_io_provider_answer('any', 'timeout');
$ch = curl_init("http://$address/");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT_MS, 500);
$start = hrtime(true);
var_dump(curl_exec($ch));
var_dump(curl_errno($ch) === CURLE_OPERATION_TIMEDOUT);
$ms = (hrtime(true) - $start) / 1e6;
var_dump($ms >= 450 && $ms < 4000);
var_dump(any_ops() >= 5);

// A provider that cancels the wait: the exception, not a transfer error, and no waiting
zend_test_io_provider_answer('any', 'throw');
$ch = curl_init("http://$address/");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$start = hrtime(true);
try {
    curl_exec($ch);
    echo "no exception\n";
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump((hrtime(true) - $start) / 1e6 < 2000);
zend_test_io_provider_uninstall();

proc_terminate($process);
proc_close($process);
?>
--EXPECT--
bool(false)
bool(true)
bool(true)
bool(true)
Exception: zend_test IO provider cancelled the operation
bool(true)
