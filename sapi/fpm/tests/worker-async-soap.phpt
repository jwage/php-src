--TEST--
FPM: worker mode - SOAP calls wait without holding up other requests (clients call back into the same pool)
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('soap')) die("skip Linux with soap"); ?>
--FILE--
<?php

require_once "tester.inc";

// the slow SOAP endpoint: PHP's built-in web server with several workers
$router = __DIR__ . '/worker-async-soap.router.src.php';
file_put_contents($router, <<<'PHP'
<?php
usleep(300000);
header('Content-Type: text/xml; charset=utf-8');
echo '<?xml version="1.0"?><SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/">'
    . '<SOAP-ENV:Body><ns1:helloResponse xmlns:ns1="urn:t"><return>hi ' . ($_GET['n'] ?? '?') . '</return></ns1:helloResponse>'
    . '</SOAP-ENV:Body></SOAP-ENV:Envelope>';
PHP);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$httpAddr = stream_socket_get_name($probe, false);
fclose($probe);
$server = proc_open(
    [getenv('TEST_PHP_EXECUTABLE') ?: PHP_BINARY, '-n', '-S', $httpAddr, $router],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['PHP_CLI_SERVER_WORKERS' => '8']
);
for ($i = 0; $i < 50 && !@fsockopen(...explode(':', $httpAddr)); $i++) {
    usleep(100000);
}

$script = __DIR__ . '/worker-async-soap.worker.src.php';
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    \$client = new SoapClient(null, ['location' => 'http://$httpAddr/?n=' . \$_GET['n'], 'uri' => 'urn:t', 'connection_timeout' => 5]);
    echo 'client ', \$_GET['n'], ': ', \$client->hello('x');
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 8
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

function send_request(string $address, string $query)
{
    $record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    $client = stream_socket_client("tcp://$address");
    $params = $pair('SCRIPT_FILENAME', '/x.php') . $pair('REQUEST_METHOD', 'GET') . $pair('QUERY_STRING', $query)
        . $pair('SERVER_PROTOCOL', 'HTTP/1.1') . $pair('REQUEST_URI', '/x.php?' . $query);
    fwrite($client, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    stream_set_timeout($client, 10);

    return $client;
}

$addr = $tester->getAddr();
$start = hrtime(true);
$clients = [];
for ($n = 1; $n <= 3; $n++) {
    $clients[$n] = send_request($addr, "n=$n");
}
foreach ($clients as $n => $c) {
    $body = stream_get_contents($c);
    echo preg_match('/client \d: hi \d/', $body, $m) ? $m[0] : "no answer for $n: " . substr($body, 0, 200), "\n";
}
$elapsed = (hrtime(true) - $start) / 1e9;
echo $elapsed < 1.2 ? "overlapped\n" : "serialized ($elapsed s)\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();
proc_terminate($server);
proc_close($server);

?>
Done
--EXPECT--
client 1: hi 1
client 2: hi 2
client 3: hi 3
overlapped
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-soap.worker.src.php');
@unlink(__DIR__ . '/worker-async-soap.router.src.php');
?>
