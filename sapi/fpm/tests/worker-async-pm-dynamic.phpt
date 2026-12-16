--TEST--
FPM: worker mode - pm = dynamic with worker.concurrency above 1 answers overlapping requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-pm-dynamic.worker.src.php';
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
pm = dynamic
pm.max_children = 3
pm.start_servers = 1
pm.min_spare_servers = 1
pm.max_spare_servers = 1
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
sleep(2);
$responses = $tester->multiRequest(array_map(fn ($id) => ['query' => "id=$id&ms=100"], range(7, 12)), readTimeout: 15000);
echo 'second burst: ', $ids($responses), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
burst: 1,2,3,4,5,6
overlapped: yes
second burst: 7,8,9,10,11,12
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-pm-dynamic.worker.src.php');
?>
