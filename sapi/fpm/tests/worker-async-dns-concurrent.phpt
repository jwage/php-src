--TEST--
FPM: worker mode - name lookups of overlapping requests do not share a result buffer
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-dns-concurrent.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $mine = '127.0.0.' . (int) $_GET['n'];
    $wrong = 0;
    for ($i = 0; $i < 150; $i++) {
        if (gethostbyname($mine) !== $mine) {
            $wrong++;
        }
        if (gethostbynamel($mine) !== [$mine]) {
            $wrong++;
        }
    }
    echo "wrong: $wrong";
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
worker.concurrency = 8
worker.max_helper_threads = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest(array_map(fn ($n) => ['query' => "n=$n"], range(2, 9)), readTimeout: 30000);
echo implode(',', array_map(fn ($r) => trim($r->getBody()), $responses)), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
wrong: 0,wrong: 0,wrong: 0,wrong: 0,wrong: 0,wrong: 0,wrong: 0,wrong: 0
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-dns-concurrent.worker.src.php');
?>
