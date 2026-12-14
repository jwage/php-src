--TEST--
FPM: worker mode - pm.max_requests counts the requests of all threads, none in flight is dropped
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-max-requests.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(300000);
    echo json_encode(['pid' => getmypid()]);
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
pm.max_requests = 6
catch_workers_output = yes
worker.script = $script
worker.threads = 3
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$clients = [];
for ($n = 0; $n < 18; $n++) {
    $clients[] = threads_send($tester->getAddr(), "n=$n");
}
$answered = 0;
$pids = [];
foreach ($clients as $client) {
    $answer = json_decode(threads_body($client), true);
    if (isset($answer['pid'])) {
        $answered++;
        $pids[$answer['pid']] = ($pids[$answer['pid']] ?? 0) + 1;
    }
}
echo "answered $answered of 18\n";
// 6 requests per child, plus what was in flight when the sixth was counted
echo count($pids) >= 2 ? "children were replaced\n" : 'only ' . count($pids) . " child\n";
echo max($pids) >= 6 ? "a child served at least its limit\n" : "a child served less than its limit\n";
// the second burst is served by the replacement
$more = threads_burst($tester->getAddr(), ['x', 'y']);
echo 'after: ', count(array_filter($more, fn ($r) => isset($r['pid']))), " of 2\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
answered 18 of 18
children were replaced
a child served at least its limit
after: 2 of 2
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-max-requests.worker.src.php');
?>
