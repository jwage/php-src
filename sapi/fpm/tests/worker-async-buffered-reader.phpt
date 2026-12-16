--TEST--
FPM: worker mode - a client that does not read a large buffered response does not hold up other requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-buffered-reader.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if (($_GET['big'] ?? '') === '1') {
        ob_start();
        echo str_repeat('x', 32 * 1024 * 1024);
        return;
    }
    echo 'small';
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
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$record = fn (int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
$params = '';
foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET', 'QUERY_STRING' => 'big=1'] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

/* asks for a large response and never reads it */
$stuck = stream_socket_client('tcp://' . $tester->getAddr());
fwrite($stuck, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));
usleep(500000);

$start = hrtime(true);
echo 'meanwhile: ', $tester->request()->getBody(), "\n";
echo 'quickly: ', (hrtime(true) - $start) / 1e9 < 2 ? 'yes' : 'no', "\n";
fclose($stuck);

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
meanwhile: small
quickly: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-buffered-reader.worker.src.php');
?>
