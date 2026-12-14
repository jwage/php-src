--TEST--
FPM: worker mode - malformed and hostile FastCGI input does not hurt the child or the requests in flight
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-fcgi-malformed.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(($_GET['ms'] ?? 0) * 1000);
    echo json_encode(['pid' => getmypid(), 'who' => $_GET['who'] ?? '']);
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

$record = fn (int $type, string $data, int $id = 1, int $version = 1) =>
    pack('CCnnCC', $version, $type, $id, strlen($data), 0, 0) . $data;
$length = fn (int $n) => $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
$param = fn (string $name, string $value) => $length(strlen($name)) . $length(strlen($value)) . $name . $value;
$begin = fn (int $id = 1) => $record(1, pack('nCx5', 1, 0), $id);
$valid = fn (string $who, int $ms = 0, int $id = 1) => $begin($id)
    . $record(4, $param('SCRIPT_FILENAME', '/x.php') . $param('REQUEST_METHOD', 'GET')
        . $param('QUERY_STRING', "who=$who&ms=$ms"), $id)
    . $record(4, '', $id) . $record(5, '', $id);

$send = function (string $bytes, bool $wait = true, int $timeout = 5) use ($tester) {
    $socket = stream_socket_client('tcp://' . $tester->getAddr(), $errno, $error, 5);
    fwrite($socket, $bytes);
    if (!$wait) {
        return $socket;
    }
    stream_set_timeout($socket, $timeout);
    $response = stream_get_contents($socket);
    fclose($socket);
    return $response;
};
$body = fn (string $response) => preg_match('/\r\n\r\n(\{.*?\})/s', $response, $m) ? json_decode($m[1], true) : null;

/* a request that is in flight while the garbage arrives */
$inflight = $send($valid('inflight', 1500), false);
$pid = $body($send($valid('probe')))['pid'] ?? null;
echo 'probe: ', $pid ? 'ok' : 'FAILED', "\n";

$cases = [
    'wrong version' => $record(1, pack('nCx5', 1, 0), 1, 7),
    'unknown record type' => $begin() . $record(99, 'xxxx'),
    'params name longer than the record' => $begin() . $record(4, chr(200) . chr(1) . 'abc') . $record(4, ''),
    'params length field overflow' => $begin() . $record(4, "\xff\xff\xff\xff\xff\xff\xff\xff" . 'abc') . $record(4, ''),
    'record claims more than it sends' => $begin() . pack('CCnnCC', 1, 4, 1, 60000, 0, 0) . 'short',
    'stdin without begin request' => $record(5, 'data') . $record(5, ''),
    'second request id on one connection' => $valid('first', 0, 1) . $valid('second', 0, 2),
    'padding longer than the record' => $begin() . pack('CCnnCC', 1, 4, 1, 4, 255, 0) . 'abcd',
    'only a header byte' => "\x01",
    'abort request' => $begin() . $record(2, ''),
    'empty params only' => $begin() . $record(4, '') . $record(5, ''),
    'oversized params' => $begin() . $record(4, $param('SCRIPT_FILENAME', '/x.php') . $param('X', str_repeat('a', 60000))) . $record(4, '') . $record(5, ''),
    'many small stdin records' => $valid('chunks') . '',
];
$cases['no end of params, then silence'] = $begin() . $record(4, $param('SCRIPT_FILENAME', '/x.php'));

foreach ($cases as $name => $bytes) {
    $socket = $send($bytes, false);
    stream_set_timeout($socket, 7);
    $response = stream_get_contents($socket);
    fclose($socket);
    $after = $body($send($valid('after')));
    echo str_pad($name, 40), ' child ', ($after['pid'] ?? null) === $pid ? 'unchanged' : 'DIFFERENT', "\n";
}

stream_set_timeout($inflight, 10);
echo 'in flight request: ', ($body(stream_get_contents($inflight))['who'] ?? 'LOST'), "\n";
fclose($inflight);

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
probe: ok
wrong version                            child unchanged
unknown record type                      child unchanged
params name longer than the record       child unchanged
params length field overflow             child unchanged
record claims more than it sends         child unchanged
stdin without begin request              child unchanged
second request id on one connection      child unchanged
padding longer than the record           child unchanged
only a header byte                       child unchanged
abort request                            child unchanged
empty params only                        child unchanged
oversized params                         child unchanged
many small stdin records                 child unchanged
no end of params, then silence           child unchanged
in flight request: inflight
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-fcgi-malformed.worker.src.php');
?>
