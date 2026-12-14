--TEST--
FPM: worker mode - with threads and worker.concurrency, request_terminate_timeout ends the overdue request in its thread, not the child
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-terminate-async.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'waits') {
        sleep(30);
    }
    if ($_GET['who'] === 'peer') {
        usleep(400000);
    }
    echo 'done ', $_GET['who'], ' ', getmypid();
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
request_terminate_timeout = 1
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

preg_match('/done first (\d+)/', $tester->request(query: 'who=first')->getBody(), $m);
$pid = $m[1];

$start = hrtime(true);
$waits = threads_send($tester->getAddr(), 'who=waits');
$peers = threads_burst($tester->getAddr(), ['who=peer']);
$body = threads_body($waits);
echo 'request that waits too long: ', str_contains($body, 'done') ? 'finished' : 'ended', "\n";
echo 'ended early: ', (hrtime(true) - $start) / 1e9 < 10 ? 'yes' : 'no', "\n";
// the child was not killed: the same process answers
preg_match('/done after (\d+)/', $tester->request(query: 'who=after')->getBody(), $m);
echo 'same child: ', ($m[1] ?? '') === $pid ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
request that waits too long: ended
ended early: yes
same child: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-terminate-async.worker.src.php');
?>
