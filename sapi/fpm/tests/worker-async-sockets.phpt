--TEST--
FPM: worker mode - a request blocked in socket_read(), socket_accept() or socket_connect() lets the others run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('sockets')) die("skip Linux with sockets"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-sockets.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// shared by the requests of this child, as a framework's connection would be
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
$server = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($server, '127.0.0.1', 0);
socket_listen($server);
socket_getsockname($server, $host, $port);

while (php_worker_handle_request(function () use ($pair, $server, $port) {
    switch ($_GET['who']) {
        case 'reader':
            echo 'read: ', socket_read($pair[1], 5);
            break;
        case 'accepter':
            $client = socket_accept($server);
            echo 'accepted: ', socket_read($client, 5);
            break;
        case 'writer':
            usleep(300000);
            socket_write($pair[0], 'hello');
            $c = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            socket_connect($c, '127.0.0.1', $port);
            socket_write($c, 'world');
            echo 'written';
            break;
        default:
            echo 'quick';
    }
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

$responses = $tester->multiRequest([['query' => 'who=reader'], ['query' => 'who=accepter'], ['query' => 'who=quick'], ['query' => 'who=writer']], readTimeout: 10000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody())), "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
read: hello
accepted: world
quick
written
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-sockets.worker.src.php');
