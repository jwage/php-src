--TEST--
curl_exec() keeps the connection of a handle between calls while a provider is installed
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
// A small HTTP/1.1 server that numbers its connections, so that the answer says
// whether the request arrived on a connection that was used before.
$code = <<<'CODE'
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
$serial = 0;
$clients = [];
while (true) {
    $read = array_merge([$server], $clients);
    $write = $except = [];
    if (stream_select($read, $write, $except, 30) < 1) {
        break;
    }
    foreach ($read as $stream) {
        if ($stream === $server) {
            $clients[++$serial] = stream_socket_accept($server);
        } elseif (($request = fread($stream, 8192)) === '' || $request === false) {
            fclose($stream);
            unset($clients[array_search($stream, $clients, true)]);
        } else {
            $body = 'connection ' . array_search($stream, $clients, true);
            fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
        }
    }
}
CODE;
$process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
$address = trim(fgets($pipes[1]));

$ch = curl_init("http://$address/");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

zend_test_io_provider_install();
echo curl_exec($ch), "\n";
var_dump(curl_getinfo($ch, CURLINFO_NUM_CONNECTS));
echo curl_exec($ch), "\n";
var_dump(curl_getinfo($ch, CURLINFO_NUM_CONNECTS));
var_dump(zend_test_io_provider_stats()['calls']['any'] > 0);

// the handle is not left inside a multi handle: it can be used without the provider
zend_test_io_provider_uninstall();
var_dump(curl_exec($ch));
var_dump(curl_errno($ch));

proc_terminate($process);
proc_close($process);
?>
--EXPECT--
connection 1
int(1)
connection 1
int(0)
bool(true)
string(12) "connection 2"
int(0)
