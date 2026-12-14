--TEST--
FTP waits through the provider's Poll operations, for the whole timeout when it wakes early, and is unchanged without one
--EXTENSIONS--
ftp
pcntl
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (PHP_OS_FAMILY === 'Windows') die('skip no IO hooks provider on Windows');
?>
--FILE--
<?php
require 'server.inc';

$ftp = ftp_connect('127.0.0.1', $port, 1);
if (!$ftp) die("Couldn't connect to the server");

var_dump(ftp_login($ftp, 'anonymous', 'IEUser@'));
var_dump(ftp_pasv($ftp, false));

$local_file = __DIR__ . DIRECTORY_SEPARATOR . "ftp_io_provider.txt";

// The data connection is never opened, so ftp_get() waits for it for the 1 second timeout
function get(): void {
    global $ftp, $local_file;
    $start = hrtime(true);
    try {
        var_dump(ftp_get($ftp, $local_file, 'no_data_connection', FTP_BINARY));
    } catch (Exception $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    $ms = (hrtime(true) - $start) / 1e6;
    var_dump($ms >= 900 && $ms < 5000);
}

echo "No provider\n";
get();

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
get();
var_dump(zend_test_io_provider_stats()['calls']['poll'] >= 1);

echo "A provider that wakes with nothing ready, over and over\n";
// Never ready, so the wait for the server's reply is the one second of the timeout: each wake-up
// is asked again, and none of them is taken as the timeout
zend_test_io_provider_answer('poll', 'timeout');
get();
var_dump(zend_test_io_provider_stats()['calls']['poll'] >= 10);

echo "A cancelled wait\n";
zend_test_io_provider_answer('poll', 'throw');
$start = hrtime(true);
try {
    var_dump(ftp_get($ftp, $local_file, 'no_data_connection', FTP_BINARY));
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump((hrtime(true) - $start) / 1e6 < 900);
zend_test_io_provider_uninstall();

ftp_close($ftp);
?>
--CLEAN--
<?php
@unlink(__DIR__ . DIRECTORY_SEPARATOR . "ftp_io_provider.txt");
?>
--EXPECTF--
bool(true)
bool(true)
No provider

Warning: ftp_get(): %s timed out in %s on line %d

Warning: ftp_get(): File status okay; about to open data connection. in %s on line %d
bool(false)
bool(true)
A provider that leaves the wait to the core

Warning: ftp_get(): %s timed out in %s on line %d

Warning: ftp_get(): File status okay; about to open data connection. in %s on line %d
bool(false)
bool(true)
bool(true)
A provider that wakes with nothing ready, over and over

Warning: ftp_get(): %s timed out in %s on line %d
bool(false)
bool(true)
bool(true)
A cancelled wait
Exception: zend_test IO provider cancelled the operation
bool(true)
