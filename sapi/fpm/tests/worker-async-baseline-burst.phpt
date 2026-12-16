--TEST--
FPM: worker mode - a request that starts while the first one is still being read has the loaders the script registered
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-baseline-burst.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// registered while the script boots, so every request starts with it
spl_autoload_register(function ($class) {
    if ($class === 'BootLazy') {
        eval('class BootLazy {}');
    }
});
ini_set('precision', '10');
while (php_worker_handle_request(function () {
    echo json_encode([
        'id' => $_GET['id'],
        'loaders' => count(spl_autoload_functions()),
        'lazy' => class_exists('BootLazy'),
        'precision' => ini_get('precision'),
    ]);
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

$record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
$pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
$params = fn (string $query) => $pair('SCRIPT_FILENAME', '/x.php') . $pair('REQUEST_METHOD', 'GET') . $pair('QUERY_STRING', $query)
    . $pair('SERVER_PROTOCOL', 'HTTP/1.1') . $pair('REQUEST_URI', '/x.php?' . $query);
$connect = function () use ($tester) {
    $client = stream_socket_client('tcp://' . $tester->getAddr());
    stream_set_timeout($client, 10);

    return $client;
};

$body = function ($client) {
    $raw = stream_get_contents($client);
    $out = '';
    for ($i = 0; $i + 8 <= strlen($raw);) {
        $h = unpack('Ctype/nid/nlen/Cpad', substr($raw, $i + 1, 7));
        if ($h['type'] === 6) {
            $out .= substr($raw, $i + 8, $h['len']);
        }
        $i += 8 + $h['len'] + $h['pad'];
    }

    return substr($out, strpos($out, "\r\n\r\n") + 4);
};

// the first request is sent in two parts: the child has accepted it and waits for the rest of its parameters
$first = $connect();
fwrite($first, $record(1, pack('nCx5', 1, 0)) . $record(4, $params('id=first')));
usleep(200000);

// ...and a second one, complete, is served meanwhile
$second = $connect();
fwrite($second, $record(1, pack('nCx5', 1, 0)) . $record(4, $params('id=second')) . $record(4, '') . $record(5, ''));
echo 'second: ', $body($second), "\n";

// the first one is completed
fwrite($first, $record(4, '') . $record(5, ''));
echo 'first: ', $body($first), "\n";

// and a request after both
$third = $connect();
fwrite($third, $record(1, pack('nCx5', 1, 0)) . $record(4, $params('id=third')) . $record(4, '') . $record(5, ''));
echo 'third: ', $body($third), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
second: {"id":"second","loaders":1,"lazy":true,"precision":"10"}
first: {"id":"first","loaders":1,"lazy":true,"precision":"10"}
third: {"id":"third","loaders":1,"lazy":true,"precision":"10"}
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-baseline-burst.worker.src.php');
?>
