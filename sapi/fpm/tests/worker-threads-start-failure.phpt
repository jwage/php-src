--TEST--
FPM: worker mode - a thread whose request fails to start is logged and started again, the child keeps all its threads
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts();
if (!extension_loaded('zend_test')) die('skip needs zend_test');
?>
--FILE--
<?php

require_once "worker-threads.inc";

$trigger = __DIR__ . '/worker-threads-start-failure.trigger';
$script = __DIR__ . '/worker-threads-start-failure.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boot = bin2hex(random_bytes(4));
while (php_worker_handle_request(function () use ($boot) {
    usleep(300000);
    if ($_GET['what'] === 'end') {
        // a fatal error: the thread starts its script again
        undefined_function();
    }
    echo json_encode(['boot' => $boot, 'pid' => getmypid()]);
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
php_admin_value[zend_test.rinit_bailout_file] = $trigger
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$before = threads_burst($tester->getAddr(), ['what=a', 'what=b']);
echo 'before: ', count(array_unique(array_column($before, 'boot'))), " threads\n";

// the next request startup of the child fails once: the one of the script that is restarted
touch($trigger);
threads_body(threads_send($tester->getAddr(), 'what=end'));
$tester->expectLogPattern('/thread \d: could not start the request that runs the worker script \(1 in a row\)/', timeoutSeconds: 10);
echo 'trigger used: ', file_exists($trigger) ? 'no' : 'yes', "\n";

// both threads serve again
$boots = [];
for ($try = 0; $try < 30 && count($boots) < 2; $try++) {
    $answers = threads_burst($tester->getAddr(), ['what=c', 'what=d']);
    $boots = array_unique(array_merge($boots, array_column($answers, 'boot')));
}
echo 'after: ', count($boots), " threads\n";
echo 'same child: ', count(array_unique(array_merge(array_column($before, 'pid'), array_column($answers, 'pid')))) === 1 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
before: 2 threads
trigger used: yes
after: 2 threads
same child: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-start-failure.worker.src.php');
@unlink(__DIR__ . '/worker-threads-start-failure.trigger');
?>
