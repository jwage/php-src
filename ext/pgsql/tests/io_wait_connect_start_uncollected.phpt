--TEST--
pg_connect() with an IO provider that can yield: a connection that was started but not taken when the request is torn down is finished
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

register_shutdown_function(function () use ($server) {
    zend_test_ioa_provider_uninstall();
    // PQconnectStart() opened the connection on the helper thread; the request was torn down
    // before it took it, and the abandon hook has finished it: the server sees it end
    $client = stream_socket_accept($server, 5);
    stream_set_timeout($client, 5);
    while (!feof($client) && fread($client, 1024) !== false) {
        if (stream_get_meta_data($client)['timed_out']) {
            break;
        }
    }
    var_dump(feof($client));
});

zend_test_ioa_provider_install();
// the first wait is the one for the job that starts the connection: it has finished by the
// time the wait is cancelled, and nobody took its result
zend_test_ioa_cancel_once();
pg_connect("host=127.0.0.1 port=$port dbname=x user=x connect_timeout=10");
echo "not reached\n";
?>
--EXPECT--
bool(true)
