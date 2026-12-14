--TEST--
FPM: worker mode - a request ended by request_terminate_timeout is not handled twice
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$log = __DIR__ . '/worker-async-terminate-once.calls.txt';
$script = __DIR__ . '/worker-async-terminate-once.worker.src.php';
file_put_contents($script, <<<PHP
<?php
file_put_contents('$log', "boot\n", FILE_APPEND);
while (php_worker_handle_request(function () {
    file_put_contents('$log', 'call ' . \$_GET['who'] . "\n", FILE_APPEND);
    if (\$_GET['who'] === 'waits') {
        sleep(30);
    }
    echo 'done ', \$_GET['who'];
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
request_terminate_timeout = 1
EOT;

@unlink($log);
$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

[$waits] = $tester->multiRequest([['query' => 'who=waits']], readTimeout: 15000);
echo 'request that waits too long: ', str_contains((string) $waits->getBody(), 'done') ? 'finished' : 'ended', "\n";
echo $tester->request(query: 'who=after')->getBody(), "\n";
echo $tester->request(query: 'who=again')->getBody(), "\n";

$tester->terminate();
$tester->close();
echo file_get_contents($log);

?>
Done
--EXPECT--
request that waits too long: ended
done after
done again
boot
call waits
boot
call after
call again
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-terminate-once.worker.src.php');
@unlink(__DIR__ . '/worker-async-terminate-once.calls.txt');
?>
