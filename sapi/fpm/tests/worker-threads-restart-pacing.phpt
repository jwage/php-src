--TEST--
FPM: worker mode - a request that keeps killing the script of a thread costs at most one boot a second per thread
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$boots = __DIR__ . '/worker-threads-restart-pacing.boots';
@unlink($boots);
$script = __DIR__ . '/worker-threads-restart-pacing.worker.src.php';
file_put_contents($script, <<<PHP
<?php
file_put_contents('$boots', "boot\\n", FILE_APPEND | LOCK_EX);
\$boot = bin2hex(random_bytes(4));
while (php_worker_handle_request(function () use (\$boot) {
    usleep(100000);
    if (\$_GET['what'] === 'poison') {
        undefined_function();
    }
    echo json_encode(['boot' => \$boot]);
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
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

// every round: the scripts serve a request, then a poison request kills them. Every death is quick (the script
// lived less than a second), and a script that served restarts at once only the first time
$start = hrtime(true);
for ($round = 0; $round < 5; $round++) {
    threads_burst($tester->getAddr(), ['what=ok', 'what=ok']);
    threads_burst($tester->getAddr(), ['what=poison', 'what=poison']);
}
$seconds = (hrtime(true) - $start) / 1e9;
// pauses of 0.1, 0.2, 0.4 and 0.8 s after the 2nd to the 5th death of the thread that died most
echo 'paced: ', $seconds >= 1.4 ? 'yes' : "no ($seconds s)", "\n";
echo 'boots in 5 rounds: ', substr_count(file_get_contents($boots), "boot"), " (at least 10, the two threads' first boots and one per death)\n";
echo 'child still serving: ', json_decode(threads_body(threads_send($tester->getAddr(), 'what=ok')), true)['boot'] ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECTF--
paced: yes
boots in 5 rounds: %d (at least 10, the two threads' first boots and one per death)
child still serving: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-restart-pacing.worker.src.php');
@unlink(__DIR__ . '/worker-threads-restart-pacing.boots');
?>
