--TEST--
pg_connect() with an IO provider that can yield: a server that never answers is a failed connection, not a link
--EXTENSIONS--
pgsql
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

foreach ([['early wakeups', true], ['plain waits', false]] as [$name, $early]) {
    // a provider that wakes up early (0) is not a timeout
    zend_test_ioa_provider_install($early ? ['early_ms' => 10] : []);
    $start = hrtime(true);
    // libpq never waits less than 2 seconds
    $link = pg_connect("host=127.0.0.1 port=$port dbname=x user=x connect_timeout=1", PGSQL_CONNECT_FORCE_NEW);
    $seconds = (hrtime(true) - $start) / 1e9;
    echo $name, ': ', var_export($link, true), ', ', $seconds >= 1.9 && $seconds < 6 ? 'in time' : "took $seconds", "\n";
    zend_test_ioa_provider_uninstall();
}

// a timeout too large for the arithmetic of milliseconds does not skip the attempt
zend_test_ioa_provider_install();
$link = pg_connect("host=127.0.0.1 port=1 dbname=x user=x connect_timeout=2147483647", PGSQL_CONNECT_FORCE_NEW);
var_dump($link);
zend_test_ioa_provider_uninstall();
?>
--EXPECTF--
Warning: pg_connect(): Unable to connect to PostgreSQL server: connection to server at "127.0.0.1", port %d failed: timeout expired in %s on line %d
early wakeups: false, in time

Warning: pg_connect(): Unable to connect to PostgreSQL server: connection to server at "127.0.0.1", port %d failed: timeout expired in %s on line %d
plain waits: false, in time

Warning: pg_connect(): Unable to connect to PostgreSQL server: %a in %s on line %d
bool(false)
