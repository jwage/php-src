--TEST--
FPM: worker mode - a graceful reload and a stop let the requests in flight of every thread finish
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-reload.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    // CPU-bound in a thread of its own, and a wait
    $until = hrtime(true) + 300_000_000;
    while (hrtime(true) < $until) {
    }
    usleep(500000);
    echo 'finished ', $_GET['n'] ?? '?', ' ', getmypid();
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
pid = {{FILE:PID}}
process_control_timeout = 10
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.threads = 3
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

function answer($client): string
{
    return preg_match('/finished (\d+) (\d+)/', threads_body($client), $m) ? "finished $m[1]" : 'nothing';
}

$first = $tester->request(query: 'n=0')->getBody();
preg_match('/(\d+)$/', $first, $m);
$oldPid = $m[1];

// requests in flight in all threads while the pool is reloaded
$clients = [];
for ($n = 1; $n <= 6; $n++) {
    $clients[] = threads_send($tester->getAddr(), "n=$n");
}
usleep(150000);
$tester->reload();
echo 'reload: ', implode(', ', array_map('answer', $clients)), "\n";

$body = $tester->request(query: 'n=7')->getBody();
echo 'new child: ', preg_match('/finished 7 (\d+)/', $body, $m) && $m[1] !== $oldPid ? 'yes' : 'no', "\n";

$c = [];
for ($n = 8; $n <= 10; $n++) {
    $c[] = threads_send($tester->getAddr(), "n=$n");
}
usleep(150000);
$tester->signal('QUIT');
echo 'stop: ', implode(', ', array_map('answer', $c)), "\n";
$tester->close();

?>
Done
--EXPECT--
reload: finished 1, finished 2, finished 3, finished 4, finished 5, finished 6
new child: yes
stop: finished 8, finished 9, finished 10
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-reload.worker.src.php');
?>
