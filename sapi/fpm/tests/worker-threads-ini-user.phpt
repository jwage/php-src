--TEST--
FPM: worker mode - with threads, the pool's php_value and php_flag are the default of every thread and stay changeable
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-ini-user.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boot = bin2hex(random_bytes(4));
while (php_worker_handle_request(function () use ($boot) {
    $before = [ini_get('precision'), filter_var(ini_get('html_errors'), FILTER_VALIDATE_BOOLEAN), ini_get('error_log') !== false];
    // a user level setting can be changed by the request, and is back at the pool's value for the next one
    $changed = ini_set('precision', '9');
    usleep(300000);
    echo json_encode([
        'boot' => $boot,
        'precision_default' => $before[0],
        'flag_default' => $before[1],
        'ini_set_returns_default' => $changed,
        'changed' => ini_get('precision'),
        // php.ini's value for something the pool did not set
        'untouched' => ini_get('serialize_precision'),
    ]);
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
php_value[precision] = 7
php_flag[html_errors] = on
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$answers = threads_rounds($tester->getAddr(), 2, 3);
echo 'answers: ', count($answers), ', threads that served: ', count(array_unique(array_column($answers, 'boot'))), "\n";
echo 'default of the pool in all: ', count(array_unique(array_column($answers, 'precision_default'))) === 1 ? implode(array_unique(array_column($answers, 'precision_default'))) : 'differs', "\n";
echo 'flag on in all: ', count(array_filter(array_column($answers, 'flag_default'))), "\n";
echo 'ini_set returns the default: ', implode(array_unique(array_column($answers, 'ini_set_returns_default'))), "\n";
echo 'changed in the request: ', implode(array_unique(array_column($answers, 'changed'))), "\n";
echo 'untouched: ', count(array_unique(array_column($answers, 'untouched'))), " value\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answers: 6, threads that served: 2
default of the pool in all: 7
flag on in all: 6
ini_set returns the default: 7
changed in the request: 9
untouched: 1 value
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-ini-user.worker.src.php');
?>
