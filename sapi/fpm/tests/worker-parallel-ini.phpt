--TEST--
FPM: worker mode - ext-parallel: the pool's php_admin_value and disable_functions hold inside a parallel runtime
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* A thread that ext-parallel starts builds its ini directives and its function table
 * from php.ini, not from the thread that applied the pool's settings (php_value,
 * php_admin_value, disable_functions). Without them the task would run outside
 * open_basedir with every function enabled, in a pool that is configured to forbid it. */
$basedir = __DIR__;
$script = parallel_script('worker-parallel-ini', <<<'BODY'
    $check = function () {
        return [
            'open_basedir' => ini_get('open_basedir'),
            'basedir_locked' => @ini_set('open_basedir', '/') === false,
            'reads_outside' => @file_get_contents('/etc/passwd') !== false,
            'memory_limit' => ini_get('memory_limit'),
            'memory_locked' => @ini_set('memory_limit', '512M') === false,
            'display_errors_locked' => @ini_set('display_errors', '1') === false,
            'exec_disabled' => !function_exists('exec') && !function_exists('system'),
            'disable_functions' => ini_get('disable_functions'),
            'others_enabled' => function_exists('shell_exec') && function_exists('strlen'),
            'default_value' => ini_get('precision'),
            'default_value_free' => @ini_set('precision', '10') !== false,
        ];
    };
    $runtime = new Runtime();
    // two runtimes, one thread each: both start from php.ini and must get the pool's settings
    $second = new Runtime();
    echo json_encode(['request' => $check(), 'runtime' => parallel_wait($runtime->run($check)), 'second' => parallel_wait($second->run($check))]);
BODY);

foreach ([1, 2] as $threads) {
    $tester = new FPM\Tester(parallel_config($script, 2, $threads, <<<EOT
php_admin_value[open_basedir] = $basedir
php_admin_value[memory_limit] = 192M
php_admin_flag[display_errors] = off
php_admin_value[disable_functions] = exec,system
php_value[precision] = 12
EOT));
    parallel_start($tester);
    $answer = json_decode($tester->request()->getBody(), true);
    echo "== threads $threads\n";
    foreach (['request', 'runtime', 'second'] as $where) {
        $got = $answer[$where];
        echo str_pad($where, 8), $got === $answer['request'] ? 'same as the request' : 'DIFFERENT ' . json_encode($got), "\n";
    }
    $request = $answer['request'];
    echo 'open_basedir held and locked, nothing read outside: ', $request['open_basedir'] === $basedir && $request['basedir_locked'] && !$request['reads_outside'] ? 'yes' : 'no', "\n";
    echo 'memory_limit 192M locked: ', $request['memory_limit'] === '192M' && $request['memory_locked'] ? 'yes' : 'no', "\n";
    echo 'display_errors locked: ', $request['display_errors_locked'] ? 'yes' : 'no', "\n";
    echo 'exec and system disabled, the rest not: ', $request['exec_disabled'] && $request['disable_functions'] === 'exec,system' && $request['others_enabled'] ? 'yes' : 'no', "\n";
    echo 'php_value default 12, free to change: ', $request['default_value'] === '12' && $request['default_value_free'] ? 'yes' : 'no', "\n";
    $tester->terminate();
    $tester->expectLogTerminatingNotices();
    $tester->close();
}

?>
Done
--EXPECT--
== threads 1
request same as the request
runtime same as the request
second  same as the request
open_basedir held and locked, nothing read outside: yes
memory_limit 192M locked: yes
display_errors locked: yes
exec and system disabled, the rest not: yes
php_value default 12, free to change: yes
== threads 2
request same as the request
runtime same as the request
second  same as the request
open_basedir held and locked, nothing read outside: yes
memory_limit 192M locked: yes
display_errors locked: yes
exec and system disabled, the rest not: yes
php_value default 12, free to change: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-ini.worker.src.php');
?>
