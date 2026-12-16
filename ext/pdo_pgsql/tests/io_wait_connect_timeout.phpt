--TEST--
PDO::__construct() with an IO provider that can yield: a server that never answers is a failed connection
--EXTENSIONS--
pdo_pgsql
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
// a server that takes the connection and never speaks
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

zend_test_ioa_provider_install(['early_ms' => 10]);
$start = hrtime(true);
try {
    // libpq never waits less than 2 seconds
    new PDO("pgsql:host=127.0.0.1;port=$port;dbname=x", 'x', 'x', [PDO::ATTR_TIMEOUT => 1]);
    echo "connected\n";
} catch (PDOException $e) {
    echo $e->getMessage(), "\n";
}
$seconds = (hrtime(true) - $start) / 1e9;
echo $seconds >= 1.9 && $seconds < 6 ? "in time\n" : "took $seconds\n";
zend_test_ioa_provider_uninstall();
?>
--EXPECTF--
SQLSTATE[08006] [7] connection to server at "127.0.0.1", port %d failed: timeout expired
in time
