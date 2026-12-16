--TEST--
FPM: ZTS - disable_functions of a pool without threads leaves the process wide function table alone
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

/* The function tables of the threads of a ZTS process hold the very structures of the process wide
 * table. disable_functions is applied to the table of the child's thread after the startup, so the
 * functions it removes must not be freed: the process wide table still has them, and the tables of
 * threads that start later (ext-parallel's runtimes) and the shutdown of the child use it. A thread
 * of the child that is started later must have exactly the functions the main one has. */
$script = __DIR__ . '/worker-threads-one-disable-functions.src.php';
file_put_contents($script, <<<'PHP'
<?php
echo json_encode([
    'strrev_gone' => !function_exists('strrev'),
    'others_there' => function_exists('strlen') && function_exists('str_repeat'),
    // the table of a thread that starts later is built from the process wide table; a freed function in
    // it is found when the table is walked
    'walk' => count(get_defined_functions()['internal']) > 100,
]);
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
php_admin_value[disable_functions] = strrev
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();
echo $tester->request(scriptFilename: $script)->getBody(), "\n";
$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
{"strrev_gone":true,"others_there":true,"walk":true}
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-one-disable-functions.src.php');
?>
