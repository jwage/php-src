--TEST--
FPM: worker mode - with threads and worker.concurrency, request_terminate_timeout ends the child when the loop of one thread never runs again
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

/* A request that never gives way keeps its thread's request loop from running, which the master
 * looks for: the loop of every thread marks that it runs, and the oldest mark counts. The other
 * thread goes on running its loop, which must not hide the one that stopped. */
$script = __DIR__ . '/worker-threads-terminate-spin.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $who = $_GET['who'] ?? 'peer';
    if ($who === 'spins') {
        while (true) {
        }
    }
    if ($who === 'peer') {
        usleep(300000);
    }
    echo json_encode(['who' => $who, 'pid' => getmypid()]);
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
worker.concurrency = 2
request_terminate_timeout = 2
php_admin_value[max_execution_time] = 0
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

// both threads have served: each one's loop marks that it runs
$answers = threads_rounds($tester->getAddr(), 2, 3);
$pid = $answers[0]['pid'] ?? 0;

$start = hrtime(true);
$spins = threads_send($tester->getAddr(), 'who=spins');
usleep(300000);
// the other thread is idle, and its loop goes on
$tester->expectLogPattern('/a request did not give way for \d+\.\d+ sec, terminating the child \(request_terminate_timeout\)/', timeoutSeconds: 15);
echo 'request that spins: ', threads_body($spins) !== '' ? 'answered' : 'dropped', "\n";
echo 'ended in time: ', (hrtime(true) - $start) / 1e9 < 12 ? 'yes' : 'no', "\n";

$new = 0;
for ($i = 0; $i < 50 && !$new; $i++) {
    usleep(100000);
    $new = @json_decode(threads_body(threads_send($tester->getAddr(), 'who=after')), true)['pid'] ?? 0;
}
echo $new && $new !== $pid ? "a new child serves requests\n" : "no new child\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
request that spins: dropped
ended in time: yes
a new child serves requests
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-terminate-spin.worker.src.php');
?>
