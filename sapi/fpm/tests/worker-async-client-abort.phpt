--TEST--
FPM: worker mode - clients that leave while their request waits do not harm the child or the other requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-client-abort.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['kind'] === 'slow') {
        usleep(300000);
        echo str_repeat('x', 200000);
        return;
    }
    echo 'pid:', getmypid();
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
worker.concurrency = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

function record(int $type, string $body): string
{
    return pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
}

function pair(string $name, string $value): string
{
    return chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

function send_request($address, string $query): mixed
{
    $client = stream_socket_client("tcp://$address");
    $params = pair('SCRIPT_FILENAME', '/x.php') . pair('REQUEST_METHOD', 'GET') . pair('QUERY_STRING', $query)
        . pair('SERVER_PROTOCOL', 'HTTP/1.1') . pair('REQUEST_URI', '/x.php?' . $query);
    fwrite($client, record(1, pack('nCx5', 1, 0)) . record(4, $params) . record(4, '') . record(5, ''));

    return $client;
}

$pid = trim(preg_replace('/[^[:print:]]/', '', $tester->request(query: 'kind=pid')->getBody()));

// three clients send a request that waits, then leave
$clients = [];
for ($i = 0; $i < 3; $i++) {
    $clients[] = send_request($tester->getAddr(), 'kind=slow');
}
usleep(100000);
foreach ($clients as $client) {
    fclose($client);
}

// a client that goes away in the middle of its response
$reader = send_request($tester->getAddr(), 'kind=slow');
usleep(400000);
fclose($reader);

$start = hrtime(true);
$after = trim(preg_replace('/[^[:print:]]/', '', $tester->request(query: 'kind=pid')->getBody()));
echo 'answered quickly: ', (hrtime(true) - $start) / 1e9 < 2 ? 'yes' : 'no', "\n";
echo 'same child: ', $after === $pid ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answered quickly: yes
same child: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-client-abort.worker.src.php');
?>
