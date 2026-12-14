--TEST--
FPM: worker mode - worker.threads and worker.concurrency: threads times fibers requests overlap
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-fibers.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boot = bin2hex(random_bytes(8));
while (php_worker_handle_request(function () use ($boot) {
    $start = hrtime(true);
    // a wait that lets the thread run its other requests
    usleep(500000);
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
worker.threads = 2
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$queries = [];
for ($n = 1; $n <= 8; $n++) {
    $queries[] = "id=$n";
}
$started = hrtime(true);
$results = threads_burst($tester->getAddr(), $queries);
$elapsed = (hrtime(true) - $started) / 1e9;

echo 'answered: ', count(array_filter($results, fn ($r) => isset($r['id']))), " of 8\n";
echo 'one process: ', count(array_unique(array_column($results, 'pid'))) === 1 ? 'yes' : 'no', "\n";
// four slots per thread, eight requests: both threads take some
echo 'threads: ', count(array_unique(array_column($results, 'boot'))), "\n";
echo 'overlapped: ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";
// eight 500 ms requests one after the other would take 4 s
echo 'fast: ', $elapsed < 2 ? 'yes' : "no ($elapsed s)", "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answered: 8 of 8
one process: yes
threads: 2
overlapped: yes
fast: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-fibers.worker.src.php');
?>
