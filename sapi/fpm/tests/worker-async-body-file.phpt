--TEST--
FPM: worker mode - overlapping requests read their own REQUEST_BODY_FILE
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-body-file.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $input = fopen('php://input', 'r');
    $first = fread($input, 5);
    usleep($_GET['who'] === 'a' ? 400000 : 50000);
    echo $first, '+', fread($input, 100);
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

$files = [];
foreach (['a' => '0123456789abcdefghij', 'b' => 'ABCDEFGHIJKLMNOPQRST'] as $who => $content) {
    $files[$who] = sys_get_temp_dir() . "/fpm-body-file-$who-" . getmypid();
    file_put_contents($files[$who], $content);
}
$request = fn ($who) => [
    'query' => "who=$who",
    'headers' => ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'text/plain', 'CONTENT_LENGTH' => '20', 'REQUEST_BODY_FILE' => $files[$who]],
];
[$a, $b] = $tester->multiRequest([$request('a'), $request('b') + ['delay' => 100000]], readTimeout: 10000);
echo $a->getBody(), "\n", $b->getBody(), "\n";

foreach ($files as $file) {
    unlink($file);
}
$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
01234+56789abcdefghij
ABCDE+FGHIJKLMNOPQRST
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-body-file.worker.src.php');
?>
