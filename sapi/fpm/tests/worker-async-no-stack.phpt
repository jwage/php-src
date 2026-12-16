--TEST--
FPM: worker mode - a request that gets no fiber stack is answered with 503 under its own request id
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-no-stack.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    echo 'served';
})) {
}
PHP);

/* a stack the address space cannot hold */
$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 2
php_admin_value[fiber.stack_size] = 200000G
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$record = fn (int $type, int $id, string $data) => pack('CCnnCC', 1, $type, $id, strlen($data), 0, 0) . $data;
$params = '';
foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET'] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

$socket = stream_socket_client('tcp://' . $tester->getAddr());
stream_set_timeout($socket, 10);
$id = 7;
fwrite($socket, $record(1, $id, pack('nCx5', 1, 0)) . $record(4, $id, $params) . $record(4, $id, ''));
$data = stream_get_contents($socket);
fclose($socket);

$ids = [];
$stdout = '';
for ($offset = 0; $offset + 8 <= strlen($data);) {
    $header = unpack('Cversion/Ctype/nid/nlength/Cpadding', substr($data, $offset, 8));
    $ids[$header['id']] = true;
    if ($header['type'] === 6) {
        $stdout .= substr($data, $offset + 8, $header['length']);
    }
    $ended = ($ended ?? false) || $header['type'] === 3;
    $offset += 8 + $header['length'] + $header['padding'];
}
echo 'ids: ', implode(',', array_keys($ids)), "\n";
echo 'status: ', str_contains($stdout, 'Status: 503') ? '503' : 'other', "\n";
echo 'ended: ', ($ended ?? false) ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
ids: 7
status: 503
ended: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-no-stack.worker.src.php');
?>
