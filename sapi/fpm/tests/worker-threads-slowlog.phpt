--TEST--
FPM: worker mode - request_slowlog_timeout is not available with threads: a warning at startup, no slow log entry
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-slowlog.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    // longer than the slowlog timeout
    usleep(2500000);
    echo 'slept';
})) {
}
PHP);
$slowlog = __DIR__ . '/worker-threads-slowlog.slow.log';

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
request_slowlog_timeout = 1
slowlog = $slowlog
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();
$tester->expectLogPattern('/request_slowlog_timeout does not apply with worker\.threads > 1/', checkAllLogs: true, timeoutSeconds: 5);
echo 'answer: ', $tester->request()->getBody(), "\n";
echo 'slow log empty: ', file_exists($slowlog) && filesize($slowlog) === 0 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answer: slept
slow log empty: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-slowlog.worker.src.php');
@unlink(__DIR__ . '/worker-threads-slowlog.slow.log');
?>
