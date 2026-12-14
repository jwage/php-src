--TEST--
FPM: worker mode - a restarted script that fails to boot answers with 500 after requests were served concurrently
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

/* After the first request of an async child the connection the script waits on is
 * a slot's, which the plain path (a script that never asks for a request) must not use. */
$flag = __DIR__ . '/worker-async-no-handler-restart.flag';
$script = __DIR__ . '/worker-async-no-handler-restart.worker.src.php';
file_put_contents($script, <<<PHP
<?php
if (file_exists('$flag')) {
    unlink('$flag');
    throw new Exception('cannot boot');
}
while (php_worker_handle_request(function () {
    if ((\$_GET['crash'] ?? '') === '1') {
        file_put_contents('$flag', '1');
        throw new Exception('crash');
    }
    echo 'served';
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
worker.concurrency = 2
php_admin_flag[log_errors] = on
EOT;

@unlink($flag);
$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

echo $tester->request()->getBody(), "\n";
/* an uncaught exception restarts the script, which cannot boot the next time */
[$crashed] = $tester->multiRequest([['query' => 'crash=1']], readTimeout: 10000);
echo 'crash reported: ', str_contains((string) $crashed->getBody(), 'crash') ? 'yes' : 'no', "\n";
[$failed] = $tester->multiRequest([[]], readTimeout: 10000);
echo 'failed boot: ', trim((string) $failed->getBody()) === '' ? 'empty 500' : 'other', "\n";
echo $tester->request()->getBody(), "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
served
crash reported: yes
failed boot: empty 500
served
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-no-handler-restart.worker.src.php');
@unlink(__DIR__ . '/worker-async-no-handler-restart.flag');
?>
