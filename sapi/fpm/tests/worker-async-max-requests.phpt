--TEST--
FPM: worker mode - pm.max_requests with requests in flight: none is dropped, the child is replaced
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-max-requests.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(300000);
    echo 'done ', getmypid();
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
pm.max_requests = 4
catch_workers_output = yes
worker.script = $script
worker.concurrency = 4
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
    stream_set_timeout($client, 15);

    return $client;
}

$clients = [];
for ($n = 0; $n < 12; $n++) {
    $clients[] = send_request($tester->getAddr(), "n=$n");
}
$answered = 0;
$pids = [];
foreach ($clients as $client) {
    if (preg_match('/done (\d+)/', stream_get_contents($client), $m)) {
        $answered++;
        $pids[$m[1]] = true;
    }
}
echo "answered $answered of 12\n";
echo count($pids) >= 3 ? "children were replaced\n" : 'only ' . count($pids) . " children\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
answered 12 of 12
children were replaced
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-max-requests.worker.src.php');
?>
