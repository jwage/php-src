--TEST--
FPM: worker mode - with threads, the pool's php_admin_value and disable_functions hold in every thread
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$basedir = __DIR__;
$dir = __DIR__ . '/worker-threads-ini.dir';
@mkdir($dir);
file_put_contents("$dir/inside.txt", 'inside');
$script = __DIR__ . '/worker-threads-ini.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
$boot = bin2hex(random_bytes(4));
while (php_worker_handle_request(function () use ($boot) {
    usleep(300000);
    $inside = __DIR__ . '/worker-threads-ini.dir/inside.txt';
    echo json_encode([
        'boot' => $boot,
        'open_basedir' => ini_get('open_basedir') === __DIR__,
        // the worker script's directory is allowed, anything else is not
        'reads_inside' => @file_get_contents($inside) === 'inside',
        'reads_outside' => @file_get_contents('/etc/hostname') !== false || @file_get_contents('/etc/passwd') !== false,
        'basedir_locked' => @ini_set('open_basedir', '/') === false && ini_get('open_basedir') === __DIR__,
        'memory_locked' => @ini_set('memory_limit', '512M') === false && ini_get('memory_limit') === '192M',
        'display_errors_off' => !filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN),
        'display_errors_locked' => @ini_set('display_errors', '1') === false,
        'exec_disabled' => !function_exists('exec') && !function_exists('system') && !function_exists('passthru'),
        'exec_call_fails' => (function () { try { exec('true'); return false; } catch (Error) { return true; } })(),
        'others_enabled' => function_exists('shell_exec') && function_exists('strlen'),
        'disable_functions' => ini_get('disable_functions'),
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
php_admin_value[open_basedir] = {$basedir}
php_admin_value[memory_limit] = 192M
php_admin_flag[display_errors] = off
php_admin_value[disable_functions] = exec,system,passthru
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$answers = threads_rounds($tester->getAddr(), 2, 3);
$boots = array_unique(array_column($answers, 'boot'));
echo 'answers: ', count($answers), ', threads that served: ', count($boots) === 2 ? 'two' : count($boots), "\n";
$expected = [
    'open_basedir' => true, 'reads_inside' => true, 'reads_outside' => false, 'basedir_locked' => true,
    'memory_locked' => true, 'display_errors_off' => true, 'display_errors_locked' => true,
    'exec_disabled' => true, 'exec_call_fails' => true, 'others_enabled' => true,
    'disable_functions' => 'exec,system,passthru',
];
foreach ($boots as $boot) {
    foreach ($answers as $answer) {
        if ($answer['boot'] !== $boot) {
            continue;
        }
        unset($answer['boot']);
        $diff = array_diff_assoc($answer, $expected);
        echo 'thread ', array_search($boot, array_values($boots)) + 1, ': ', $diff ? json_encode($diff) : 'as configured', "\n";
        break;
    }
}
// every answer of every thread, not only the first
$bad = 0;
foreach ($answers as $answer) {
    unset($answer['boot']);
    $bad += $answer === $expected ? 0 : 1;
}
echo 'answers that differ: ', $bad, "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answers: 6, threads that served: two
thread 1: as configured
thread 2: as configured
answers that differ: 0
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-ini.worker.src.php');
@unlink(__DIR__ . '/worker-threads-ini.dir/inside.txt');
@rmdir(__DIR__ . '/worker-threads-ini.dir');
?>
