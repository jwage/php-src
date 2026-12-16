--TEST--
FPM: worker mode - pm = ondemand with worker.concurrency above 1 answers overlapping requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-pm-ondemand.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep($_GET['ms'] * 1000);
    echo json_encode(['id' => $_GET['id'], 'pid' => getmypid()]);
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = ondemand
pm.max_children = 3
pm.process_idle_timeout = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$ids = fn (array $responses) => implode(',', array_column(array_map(fn ($r) => json_decode($r->getBody(), true), $responses), 'id'));

/* more requests than one child holds: each is answered, none is lost or answered twice */
$start = hrtime(true);
$responses = $tester->multiRequest(array_map(fn ($id) => ['query' => "id=$id&ms=700"], range(1, 6)), readTimeout: 15000);
echo 'burst: ', $ids($responses), "\n";
echo 'overlapped: ', (hrtime(true) - $start) / 1e9 < 3.0 ? 'yes' : 'no', "\n";

/* the pool goes on serving, also after the process manager adjusted the number of children */
sleep(3);
$responses = $tester->multiRequest(array_map(fn ($id) => ['query' => "id=$id&ms=100"], range(7, 12)), readTimeout: 15000);
echo 'second burst: ', $ids($responses), "\n";

/* a short request ends while a long one runs, and the child reports itself idle for longer than
 * pm.process_idle_timeout: the long one is still answered, and a request that arrives meanwhile is too */
[$long, $short] = $tester->multiRequest([
    ['query' => 'id=long&ms=3500'], ['query' => 'id=short&ms=10', 'delay' => 200000],
], readTimeout: 15000);
echo 'long: ', json_decode($long->getBody(), true)['id'] ?? 'LOST', "\n";
echo 'short: ', json_decode($short->getBody(), true)['id'] ?? 'LOST', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
burst: 1,2,3,4,5,6
overlapped: yes
second burst: 7,8,9,10,11,12
long: long
short: short
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-pm-ondemand.worker.src.php');
?>
