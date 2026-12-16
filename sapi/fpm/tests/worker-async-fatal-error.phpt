--TEST--
FPM: worker mode - a fatal error in one request lets the others finish
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-fatal-error.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(200000);
    if ($_GET['who'] === 'broken') {
        undefined_function();
    }
    echo 'ok ', $_GET['who'];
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

$responses = $tester->multiRequest([['query' => 'who=a'], ['query' => 'who=broken'], ['query' => 'who=c']], readTimeout: 10000);
foreach ($responses as $i => $response) {
    // requests running next to the broken one are not harmed by it
    $body = (string) $response->getBody();
    echo $i, ': ', str_contains($body, 'Fatal error') ? 'fatal error reported' : trim($body), "\n";
}

echo $tester->request(query: 'who=after')->getBody(), "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
0: ok a
1: fatal error reported
2: ok c
ok after
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-fatal-error.worker.src.php');
?>
