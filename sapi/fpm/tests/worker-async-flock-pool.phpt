--TEST--
FPM: worker mode - requests waiting for a session lock do not use up the helper threads
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-flock-pool.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    // every request wants the same session: one holds the lock and then needs a
    // helper thread (name lookup) while the others wait for the lock
    session_id('flockpoolsession');
    session_start(['save_path' => sys_get_temp_dir()]);
    usleep(200000);
    $ip = gethostbyname('localhost');
    session_write_close();
    echo 'ok';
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
worker.concurrency = 8
worker.max_helper_threads = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest(array_fill(0, 6, []), readTimeout: 20000);
echo implode(',', array_map(fn ($r) => trim($r->getBody()), $responses)), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
ok,ok,ok,ok,ok,ok
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-flock-pool.worker.src.php');
@unlink(sys_get_temp_dir() . '/sess_flockpoolsession');
?>
