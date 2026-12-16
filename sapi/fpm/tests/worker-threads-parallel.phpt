--TEST--
FPM: worker mode - worker.threads runs CPU-bound requests in parallel in one child
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-parallel.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// what the script keeps from booting: one per thread
$boot = bin2hex(random_bytes(8));
while (php_worker_handle_request(function () use ($boot) {
    $start = hrtime(true);
    // computes for a while, never waits
    $until = $start + 400_000_000;
    while (hrtime(true) < $until) {
    }
    echo json_encode(['id' => $_GET['id'], 'pid' => getmypid(), 'boot' => $boot, 'start' => $start, 'end' => hrtime(true)]);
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
worker.threads = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$started = hrtime(true);
$results = threads_burst($tester->getAddr(), ['id=1', 'id=2', 'id=3', 'id=4']);
$elapsed = (hrtime(true) - $started) / 1e9;

echo 'ids: ', implode(',', array_column($results, 'id')), "\n";
echo 'one process: ', count(array_unique(array_column($results, 'pid'))) === 1 ? 'yes' : 'no', "\n";
echo 'four threads: ', count(array_unique(array_column($results, 'boot'))), "\n";
// four 400 ms requests one after the other would take 1.6 s
echo 'overlapped: ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";
echo 'parallel: ', $elapsed < 1.2 ? 'yes' : "no ($elapsed s)", "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
ids: 1,2,3,4
one process: yes
four threads: 4
overlapped: yes
parallel: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-parallel.worker.src.php');
?>
