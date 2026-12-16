--TEST--
FPM: worker mode - requests overlap while one waits (worker.concurrency)
--SKIPIF--
<?php
include "skipif.inc";
if (!function_exists('stream_socket_pair') || PHP_OS_FAMILY !== 'Linux') die("skip needs sockets, Linux");
?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-overlap.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $start = hrtime(true);
    // a wait on a socket, answered by the other end after a while
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $client = stream_socket_client(stream_socket_get_name($server, false));
    stream_set_blocking($client, true);
    $peer = stream_socket_accept($server);
    usleep(300000);
    fwrite($peer, 'x');
    $read = fread($client, 1);
    echo json_encode(['id' => $_GET['id'], 'pid' => getmypid(), 'start' => $start, 'end' => hrtime(true), 'read' => $read]);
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

$responses = $tester->multiRequest([
    ['query' => 'id=1'], ['query' => 'id=2'], ['query' => 'id=3'], ['query' => 'id=4'],
], readTimeout: 10000);
$results = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);

echo 'ids: ', implode(',', array_column($results, 'id')), "\n";
echo 'one process: ', count(array_unique(array_column($results, 'pid'))) === 1 ? 'yes' : 'no', "\n";
// sequential requests would finish one before the next one starts
echo 'overlapped: ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";
echo 'data: ', implode('', array_column($results, 'read')), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
ids: 1,2,3,4
one process: yes
overlapped: yes
data: xxxx
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-overlap.worker.src.php');
?>
