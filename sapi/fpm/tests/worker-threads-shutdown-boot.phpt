--TEST--
FPM: worker mode - a thread whose script ended during a graceful stop does not boot the application again
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$boots = __DIR__ . '/worker-threads-shutdown-boot.boots';
@unlink($boots);
$script = __DIR__ . '/worker-threads-shutdown-boot.worker.src.php';
file_put_contents($script, <<<PHP
<?php
file_put_contents('$boots', "boot\\n", FILE_APPEND | LOCK_EX);
while (php_worker_handle_request(function () {
    usleep(700000);
    if (\$_GET['what'] === 'poison') {
        undefined_function();
    }
    echo 'finished';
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
worker.threads = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();
$tester->request(query: 'what=ok');

$before = substr_count(file_get_contents($boots), "boot");
$ok = threads_send($tester->getAddr(), 'what=ok');
$poison = threads_send($tester->getAddr(), 'what=poison');
usleep(200000);
$tester->signal('QUIT');
echo 'request in flight: ', threads_body($ok), "\n";
echo 'poisoned request answered: ', str_contains(threads_body($poison), 'Fatal error') ? 'yes' : 'no', "\n";
$tester->close();
echo 'boots after the stop was asked: ', substr_count(file_get_contents($boots), "boot") - $before, "\n";

?>
Done
--EXPECT--
request in flight: finished
poisoned request answered: yes
boots after the stop was asked: 0
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-shutdown-boot.worker.src.php');
@unlink(__DIR__ . '/worker-threads-shutdown-boot.boots');
?>
