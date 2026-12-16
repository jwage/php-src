--TEST--
FPM: worker mode - stream_socket_recvfrom(), stream_socket_sendto(), fwrite() with no timeout and stream_socket_accept() let the others run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-io-socket.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// shared by the requests of this child, as a framework's connection would be
$recv = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$send = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$write = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$server = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
stream_set_timeout($write[0], -1);

$drain = function ($s, int $want): int {
    stream_set_timeout($s, 5);
    $got = 0;
    while ($got < $want && ($d = fread($s, 65536)) !== false && $d !== '') {
        $got += strlen($d);
    }
    return $got;
};

while (php_worker_handle_request(function () use ($recv, $send, $write, $server, $port, $drain) {
    $start = hrtime(true);
    $fast = fn () => (hrtime(true) - $start) / 1e9 < 3 ? 'fast' : 'slow';
    $big = str_repeat('x', 4 * 1024 * 1024);
    switch ($_GET['who']) {
        case 'recvfrom':
            // blocks until the peer writes, with no timeout of its own
            echo 'recvfrom: ', stream_socket_recvfrom($recv[1], 5), ' ', $fast();
            break;
        case 'sendto':
            // the buffer is full until the peer reads
            echo 'sendto: ', stream_socket_sendto($send[0], $big), ' ', $fast();
            break;
        case 'fwrite':
            // timeout -1: a plain blocking send
            echo 'fwrite: ', fwrite($write[0], $big), ' ', $fast();
            break;
        case 'accept':
            $c = @stream_socket_accept($server, 5);
            echo 'accept: ', $c ? 'accepted' : 'timeout', ' ', $fast();
            break;
        case 'peer':
            usleep(400000);
            fwrite($recv[0], 'hello');
            $c = stream_socket_client("tcp://127.0.0.1:$port");
            $a = $drain($send[1], 4 * 1024 * 1024);
            $b = $drain($write[1], 4 * 1024 * 1024);
            echo 'peer: ', $a, ' ', $b;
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
request_terminate_timeout = 20
worker.script = $script
worker.concurrency = 8
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest([
    ['query' => 'who=recvfrom'], ['query' => 'who=sendto'], ['query' => 'who=fwrite'],
    ['query' => 'who=accept'], ['query' => 'who=quick'], ['query' => 'who=peer'],
], readTimeout: 30000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody() ?? '')), "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
recvfrom: hello fast
sendto: 4194304 fast
fwrite: 4194304 fast
accept: accepted fast
quick
peer: 4194304 4194304
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-socket.worker.src.php');
