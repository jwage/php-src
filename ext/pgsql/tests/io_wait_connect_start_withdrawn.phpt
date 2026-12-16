--TEST--
pg_connect() with an IO provider that can yield: a connection start that no helper thread took when the request is torn down does not run
--EXTENSIONS--
pgsql
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

register_shutdown_function(function () use ($server) {
    zend_test_ioa_provider_uninstall();
    usleep(1400000);
    // the connection was never started, and nothing started it later
    var_dump(stream_socket_accept($server, 0.2));
});

zend_test_ioa_provider_install();
// every helper thread is busy for a second
zend_test_offload_occupy(4, 1000);
zend_test_ioa_cancel_once();
pg_connect("host=127.0.0.1 port=$port dbname=x user=x connect_timeout=10");
echo "not reached\n";
?>
--EXPECTF--
Warning: stream_socket_accept(): Accept failed: %s in %s on line %d
bool(false)
