--TEST--
FPM: worker mode - worker.* settings that mean nothing, or cannot be, are reported
--SKIPIF--
<?php include "skipif.inc"; ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-conf-settings.worker.src.php';
file_put_contents($script, "<?php\nwhile (php_worker_handle_request(function () {})) {\n}\n");

$pool = <<<EOT
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
EOT;

/* settings of the async mode without a worker script */
foreach (['worker.concurrency = 4', 'worker.max_helper_threads = 2', 'worker.blocking_warning_ms = 100'] as $setting) {
    $tester = new FPM\Tester("[global]\nerror_log = {{FILE:LOG}}\n$pool\n$setting\n");
    $tester->testConfig();
}

/* values that cannot be */
foreach (['worker.concurrency = -1', 'worker.max_helper_threads = -1', 'worker.blocking_warning_ms = -5'] as $setting) {
    $tester = new FPM\Tester("[global]\nerror_log = {{FILE:LOG}}\n$pool\nworker.script = $script\n$setting\n");
    $tester->testConfig();
}

/* limits are applied, and said */
$tester = new FPM\Tester("[global]\nerror_log = {{FILE:LOG}}\n$pool\nworker.script = $script\nworker.concurrency = 5000\n"
    . "worker.max_helper_threads = 100\nrequest_slowlog_timeout = 5\nslowlog = {{FILE:LOG:SLOW}}\n");
$tester->start();
$tester->expectLogWarning('\[pool unconfined\] worker.concurrency is limited to 1024, using that instead of 5000');
$tester->expectLogWarning('\[pool unconfined\] worker.max_helper_threads is limited to 64, using that instead of 100');
$tester->expectLogWarning('\[pool unconfined\] request_slowlog_timeout is not used with worker.concurrency above 1');
$tester->expectLogStartNotices();
echo "started\n";
$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms need worker.script
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms need worker.script
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms need worker.script
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms cannot be negative
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms cannot be negative
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
ERROR: [pool unconfined] worker.concurrency, worker.max_helper_threads and worker.blocking_warning_ms cannot be negative
ERROR: failed to post process the configuration
ERROR: FPM initialization failed
started
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-conf-settings.worker.src.php');
?>
