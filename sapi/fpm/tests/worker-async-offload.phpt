--TEST--
FPM: worker mode - a call run on a helper thread does not hold up other requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY === 'Windows') die("skip no threads here"); if (!extension_loaded('zend_test')) die("skip zend_test required"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-offload.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'slow') {
        zend_test_offload_sleep(1500);
        echo microtime(true);
        return;
    }
    echo microtime(true);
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

[$slow, $quick1, $quick2] = $tester->multiRequest([['query' => 'who=slow'], ['query' => 'who=quick'], ['query' => 'who=quick']], readTimeout: 10000);
$end = fn ($r) => (float) preg_replace('/[^0-9.]/', '', substr(trim($r->getBody()), -18));
echo 'quick requests finished while the slow one waited: ',
    $end($quick1) < $end($slow) - 1.0 && $end($quick2) < $end($slow) - 1.0 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
quick requests finished while the slow one waited: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-offload.worker.src.php');
?>
