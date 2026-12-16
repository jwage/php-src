--TEST--
FPM: worker mode - a request whose headers are sent keeps its session ini settings and error_get_last() across a wait
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-ini-headers-sent.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'a') {
        ini_set('session.name', 'MYSESSION');
        ini_set('session.gc_maxlifetime', '4321');
        @trigger_error('kept', E_USER_WARNING);
        // the headers go out now
        echo "first\n";
        flush();
        usleep(300000);
        echo ini_get('session.name'), ' ', ini_get('session.gc_maxlifetime'), ' ', error_get_last()['message'] ?? 'none', "\n";
        return;
    }
    usleep(100000);
    echo 'other: ', ini_get('session.name'), ' ', error_get_last()['message'] ?? 'none', "\n";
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
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

[$a, $b] = $tester->multiRequest([['query' => 'who=a'], ['query' => 'who=b', 'delay' => 100000]], readTimeout: 10000);
echo $a->getBody(), "\n";
echo $b->getBody(), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
first
MYSESSION 4321 kept
other: PHPSESSID none
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-ini-headers-sent.worker.src.php');
?>
