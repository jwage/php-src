--TEST--
FPM: worker mode - worker.threads = 1 is a child without threads
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-threads-one.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boots = 0;
$boots++;
while (php_worker_handle_request(function () use (&$boots) {
    // one entry for the one thread of a process
    echo json_encode(['pid' => getmypid(), 'tasks' => count(glob('/proc/self/task/*')) - count(glob('/proc/' . explode(' ', file_get_contents('/proc/self/stat'))[3] . '/task/*')), 'boots' => $boots]);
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
worker.threads = 1
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$answers = [];
for ($n = 0; $n < 3; $n++) {
    $answers[] = json_decode($tester->request()->getBody(), true);
}
echo 'one process: ', count(array_unique(array_column($answers, 'pid'))) === 1 ? 'yes' : 'no', "\n";
// the master's own thread count is the baseline: a sanitizer adds helper threads to every process
// (a ThreadSanitizer build has one more in the child than in the master)
$extra = getenv('TSAN_OPTIONS') === false ? 0 : 1;
echo 'tasks more than the master: ', implode(',', array_map(fn ($n) => $n - $extra, array_unique(array_column($answers, 'tasks')))), "\n";
echo 'booted once: ', implode(',', array_unique(array_column($answers, 'boots'))), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
one process: yes
tasks more than the master: 0
booted once: 1
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-one.worker.src.php');
?>
