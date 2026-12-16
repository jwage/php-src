--TEST--
FPM: worker mode - a userland Fiber that blocks in a hooked call lets other requests run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-userland-fiber.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$shared = null;
while (php_worker_handle_request(function () use (&$shared) {
    $start = hrtime(true);
    $out = ['id' => $_GET['id']];
    switch ($_GET['kind']) {
        case 'fiber':     // the request's code runs in a Fiber that sleeps
            $fiber = new Fiber(function () { usleep(300000); return 'woke'; });
            $fiber->start();
            $out['value'] = $fiber->getReturn();
            break;
        case 'nested':    // a Fiber in a Fiber, the inner one waits on a socket
            $outer = new Fiber(function () {
                $inner = new Fiber(function () {
                    $server = stream_socket_server('tcp://127.0.0.1:0');
                    $client = stream_socket_client(stream_socket_get_name($server, false));
                    $peer = stream_socket_accept($server);
                    usleep(300000);
                    fwrite($peer, 'x');
                    return fread($client, 1);
                });
                $inner->start();
                return $inner->getReturn();
            });
            $outer->start();
            $out['value'] = $outer->getReturn();
            break;
        case 'suspend':   // the Fiber suspends by itself after its wait: the request resumes it
            $fiber = new Fiber(function () { usleep(300000); Fiber::suspend('first'); usleep(100000); return 'second'; });
            $out['value'] = [$fiber->start(), $fiber->resume() ?? $fiber->getReturn()];
            break;
        case 'park':      // a Fiber that waits is stored for another request to touch
            if ($_GET['id'] === 'A') {
                $shared = new Fiber(function () { usleep(600000); Fiber::suspend('s'); });
                $shared->start();
            } else {
                usleep(150000);
                try {
                    $shared->resume();
                } catch (FiberError $e) {
                    $out['error'] = $e->getMessage();
                }
            }
            break;
    }
    $out['start'] = $start;
    $out['end'] = hrtime(true);
    echo json_encode($out);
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

foreach (['fiber', 'nested', 'suspend'] as $kind) {
    $responses = $tester->multiRequest([
        ['query' => "kind=$kind&id=1"], ['query' => "kind=$kind&id=2"], ['query' => "kind=$kind&id=3"], ['query' => "kind=$kind&id=4"],
    ], readTimeout: 10000);
    $results = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);
    echo $kind, ': values ', implode('|', array_unique(array_map('json_encode', array_column($results, 'value')))),
        ', overlapped ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";
}

// a Fiber parked in a hooked call belongs to its request: another one cannot resume it
$responses = $tester->multiRequest([['query' => 'kind=park&id=A'], ['query' => 'kind=park&id=B']], readTimeout: 10000);
$results = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);
echo 'park: ', $results[1]['error'] ?? 'no error', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
fiber: values "woke", overlapped yes
nested: values "x", overlapped yes
suspend: values ["first","second"], overlapped yes
park: Cannot resume a fiber that is not suspended
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-userland-fiber.worker.src.php');
?>
