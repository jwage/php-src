--TEST--
FPM: worker mode - a thread that loses the race for a connection does not stop serving its requests
--SKIPIF--
<?php
include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts();
?>
--FILE--
<?php

require_once "tester.inc";

/* Two threads listen on one socket and wake together for a new connection; one of them gets it and
 * the other one's accept() fails. That thread must go back to its requests at once: waiting for the
 * next connection there holds up every request it has in flight (for half a second) */
$script = __DIR__ . '/worker-threads-accept-race.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(150000);
    echo 'ok';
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
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$slow = 0;
for ($round = 0; $round < 30; $round++) {
    $started = hrtime(true);
    $tester->multiRequest([[], [], []], readTimeout: 10000);
    // three requests of 150 ms at the same time take about that long; one held up by a blocked accept()
    // takes 650 ms or more
    $slow += (hrtime(true) - $started) / 1e9 > 0.5;
}
echo 'rounds held up: ', $slow, "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
rounds held up: 0
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-accept-race.worker.src.php');
?>
