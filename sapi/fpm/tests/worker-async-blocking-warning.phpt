--TEST--
FPM: worker mode - worker.blocking_warning_ms logs a request that holds up the others without waiting
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-blocking-warning.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['kind'] === 'busy') {
        $until = hrtime(true) + 300000000;
        while (hrtime(true) < $until) {
        }
    }
    usleep(500000);
    echo 'done';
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
worker.blocking_warning_ms = 100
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
        . $pair('SERVER_PROTOCOL', 'HTTP/1.1') . $pair('REQUEST_URI', '/slow.php?' . $query);
    fwrite($client, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    stream_set_timeout($client, 10);

    return $client;
}

$waiting = send_request($tester->getAddr(), 'kind=wait');
usleep(150000);
$busy = send_request($tester->getAddr(), 'kind=busy');
stream_get_contents($waiting);
stream_get_contents($busy);

$tester->expectLogWarning('child \d+ said into stderr: "WARNING: child \d+, a request ran for \d+ ms without waiting and held up 1 others \(worker\.blocking_warning_ms\): \/slow\.php\?kind=busy"', 'unconfined');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-blocking-warning.worker.src.php');
?>
