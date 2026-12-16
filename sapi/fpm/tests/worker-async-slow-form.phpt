--TEST--
FPM: worker mode - a form that is slow to arrive does not hold up other requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-slow-form.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    echo isset($_POST['a']) ? 'form ' . $_POST['a'] : 'plain';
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
foreach ([
    'SCRIPT_FILENAME' => $script,
    'SCRIPT_NAME' => '/index.php',
    'REQUEST_METHOD' => 'POST',
    'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    'CONTENT_LENGTH' => '3',
] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

/* the headers, then the body after a pause */
$slow = stream_socket_client('tcp://' . $tester->getAddr());
fwrite($slow, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));
usleep(300000);

$start = hrtime(true);
$other = $tester->request()->getBody();
$took = (hrtime(true) - $start) / 1e9;
echo 'other request meanwhile: ', $other, "\n";
echo 'without waiting for the form: ', $took < 1 ? 'yes' : 'no', "\n";

fwrite($slow, $record(5, 'a=1') . $record(5, ''));
$response = stream_get_contents($slow);
fclose($slow);
echo 'slow request: ', preg_match('/\r\n\r\n(form \d|plain)/', $response, $m) ? $m[1] : $response, "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
other request meanwhile: plain
without waiting for the form: yes
slow request: form 1
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-slow-form.worker.src.php');
?>
