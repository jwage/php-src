--TEST--
FPM: worker mode - a body over post_max_size is answered, with a warning raised before the request runs
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

/* The body is over post_max_size: reading the request raises a warning in the fiber's start frame,
 * which had no function name (NULL dereference, the child crashed). */
$script = __DIR__ . '/worker-async-unread-body.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    echo 'answered';
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR:UDS}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 2
php_admin_value[post_max_size] = 64K
php_admin_value[display_errors] = 0
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$record = fn (int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
$size = 4 * 1024 * 1024;
$params = '';
foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/octet-stream',
    'CONTENT_LENGTH' => (string) $size] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

$socket = stream_socket_client('unix://' . $tester->getAddr('uds'));
stream_set_timeout($socket, 10);
fwrite($socket, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));
/* the whole body, then the response */
$written = 0;
$block = str_repeat('x', 8000);
for ($i = 0; $i < $size / 8000 && ($n = @fwrite($socket, $record(5, $block))) !== false && $n > 0; $i++) {
    $written += strlen($block);
}
@fwrite($socket, $record(5, ''));
echo 'body written: ', $written >= $size - 8000 ? 'yes' : "no ($written)", "\n";
$data = (string) @stream_get_contents($socket);
fclose($socket);
echo 'answered: ', str_contains($data, 'answered') ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
body written: yes
answered: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-unread-body.worker.src.php');
?>
