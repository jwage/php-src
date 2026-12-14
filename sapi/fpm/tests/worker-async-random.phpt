--TEST--
FPM: worker mode - overlapping requests have their own mt_rand() state
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-random.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'first') {
        mt_srand(1);
        $a = mt_rand();
        usleep(400000);
        echo json_encode([$a, mt_rand()]);
        return;
    }
    usleep(100000);
    mt_srand(2);
    mt_rand();
    echo 'other';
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

mt_srand(1);
$expected = [mt_rand(), mt_rand()];

[$first, $other] = $tester->multiRequest([['query' => 'who=first'], ['query' => 'who=other']], readTimeout: 10000);
echo 'other request ran: ', $other->getBody(), "\n";
echo 'sequence of the first: ', json_decode($first->getBody()) === $expected ? 'unchanged' : 'disturbed', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
other request ran: other
sequence of the first: unchanged
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-random.worker.src.php');
?>
