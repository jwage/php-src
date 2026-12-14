--TEST--
FPM: worker mode - every thread boots the worker script once and keeps its own application
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-boot.worker.src.php';
$bootLog = __DIR__ . '/worker-threads-boot.log.txt';
file_put_contents($script, <<<PHP
<?php
// boot: runs once per thread
\$boot = bin2hex(random_bytes(4));
file_put_contents('$bootLog', "\$boot\n", FILE_APPEND | LOCK_EX);
\$served = 0;
class Counter { public static int \$requests = 0; }
while (php_worker_handle_request(function () use (\$boot, &\$served) {
    \$served++;
    Counter::\$requests++;
    usleep(100000);
    echo json_encode(['boot' => \$boot, 'served' => \$served, 'static' => Counter::\$requests]);
})) {
}
PHP);
@unlink($bootLog);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.threads = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

// enough requests that every thread serves several, three at a time
$all = [];
for ($round = 0; $round < 6; $round++) {
    $all = array_merge($all, threads_burst($tester->getAddr(), ['a', 'b', 'c']));
}

$boots = array_values(array_filter(explode("\n", file_get_contents($bootLog))));
echo 'threads booted: ', count($boots), "\n";
echo 'distinct boots: ', count(array_unique($boots)), "\n";
$perThread = [];
foreach ($all as $answer) {
    $perThread[$answer['boot']] = max($perThread[$answer['boot']] ?? 0, $answer['served']);
    // a static property belongs to the thread, like the variable
    if ($answer['served'] !== $answer['static']) {
        echo "statics shared\n";
    }
}
echo 'threads that served: ', count($perThread), "\n";
echo 'requests served: ', array_sum($perThread), "\n";
echo 'no boot after the first: ', count(file($bootLog)) === 3 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
threads booted: 3
distinct boots: 3
threads that served: 3
requests served: 18
no boot after the first: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-boot.worker.src.php');
@unlink(__DIR__ . '/worker-threads-boot.log.txt');
?>
