--TEST--
FPM: worker mode - a fatal error in one thread restarts its script and leaves the other threads serving
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-fatal-error.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boot = bin2hex(random_bytes(8));
while (php_worker_handle_request(function () use ($boot) {
    if ($_GET['who'] === 'broken') {
        usleep(100000);
        undefined_function();
    }
    $until = hrtime(true) + 600_000_000;
    while (hrtime(true) < $until) {
    }
    echo json_encode(['who' => $_GET['who'], 'pid' => getmypid(), 'boot' => $boot]);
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
worker.threads = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

// two long requests in two threads, a broken one in the third
$a = threads_send($tester->getAddr(), 'who=a');
$b = threads_send($tester->getAddr(), 'who=b');
$broken = threads_send($tester->getAddr(), 'who=broken');
$answerA = json_decode(threads_body($a), true);
$answerB = json_decode(threads_body($b), true);
$fatal = threads_body($broken);

echo 'a: ', $answerA['who'] ?? 'nothing', "\n";
echo 'b: ', $answerB['who'] ?? 'nothing', "\n";
echo 'broken: ', str_contains($fatal, 'Fatal error') ? 'fatal error reported' : 'something else', "\n";

// the thread started its script again, the child is the same, all three threads serve
$after = threads_burst($tester->getAddr(), ['who=c', 'who=d', 'who=e']);
echo 'after: ', count(array_filter($after, fn ($r) => isset($r['who']))), " of 3\n";
echo 'same child: ', count(array_unique(array_merge([$answerA['pid']], array_column($after, 'pid')))) === 1 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
a: a
b: b
broken: fatal error reported
after: 3 of 3
same child: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-fatal-error.worker.src.php');
?>
