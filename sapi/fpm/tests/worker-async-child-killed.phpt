--TEST--
FPM: worker mode - a child killed with requests in flight: the master replaces it and the next requests are served
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-child-killed.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(($_GET['slow'] ?? 0) ? 3000000 : 10000);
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
    stream_set_timeout($client, 10);

    return $client;
}

$first = stream_get_contents(send_request($tester->getAddr(), 'slow=0'));
preg_match('/done (\d+)/', $first, $m);
$pid = (int) $m[1];

$inflight = [send_request($tester->getAddr(), 'slow=1'), send_request($tester->getAddr(), 'slow=1')];
usleep(300000);
exec("kill -9 " . $pid);
foreach ($inflight as $client) {
    echo preg_match('/done/', stream_get_contents($client)) ? "answered\n" : "dropped\n";
}

// the master starts a new child; wait for it to take requests
$answer = '';
for ($i = 0; $i < 50 && !preg_match('/done (\d+)/', $answer, $m2); $i++) {
    usleep(100000);
    $answer = @stream_get_contents(send_request($tester->getAddr(), 'slow=0'));
}
echo isset($m2[1]) && (int) $m2[1] !== $pid ? "new child served a request\n" : "no new child\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
dropped
dropped
new child served a request
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-child-killed.worker.src.php');
?>
