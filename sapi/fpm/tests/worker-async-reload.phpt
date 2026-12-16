--TEST--
FPM: worker mode - a graceful reload and a stop let the requests in flight finish
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-reload.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(600000);
    echo 'finished ', $_GET['n'] ?? '?';
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
pid = {{FILE:PID}}
process_control_timeout = 10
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

function answer($client): string
{
    $data = stream_get_contents($client);
    preg_match('/finished \d/', $data, $m);

    return $m[0] ?? 'nothing (' . strlen($data) . ' bytes)';
}

// requests in flight while the pool is reloaded
$a = send_request($tester->getAddr(), 'n=1');
$b = send_request($tester->getAddr(), 'n=2');
usleep(200000);
$tester->reload();
echo 'reload: ', answer($a), ', ', answer($b), "\n";

$tester->request(query: 'n=3')->expectBody('finished 3');

// and while the master is stopped
$c = send_request($tester->getAddr(), 'n=4');
usleep(200000);
$tester->signal('QUIT');
echo 'stop: ', answer($c), "\n";
$tester->close();

?>
Done
--EXPECT--
reload: finished 1, finished 2
stop: finished 4
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-reload.worker.src.php');
?>
