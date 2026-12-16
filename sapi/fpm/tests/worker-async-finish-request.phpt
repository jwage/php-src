--TEST--
FPM: worker mode - fastcgi_finish_request() answers the client at once while the request keeps working and others run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$marker = __DIR__ . '/worker-async-finish-request.marker';
@unlink($marker);

$script = __DIR__ . '/worker-async-finish-request.worker.src.php';
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    if (\$_GET['kind'] === 'finish') {
        echo 'early';
        fastcgi_finish_request();
        usleep(500000);
        file_put_contents('$marker', 'done');
        return;
    }
    echo 'quick';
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
worker.concurrency = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$start = hrtime(true);
$tester->request(query: 'kind=finish')->expectBody('early');
echo 'client answered before the work ended: ', (hrtime(true) - $start) / 1e9 < 0.4 ? 'yes' : 'no', "\n";
echo 'work not finished yet: ', file_exists($marker) ? 'no' : 'yes', "\n";
$tester->request(query: 'kind=quick')->expectBody('quick');
echo 'other request served meanwhile: ', file_exists($marker) ? 'no' : 'yes', "\n";
usleep(800000);
echo 'work finished: ', file_exists($marker) ? 'yes' : 'no', "\n";
$tester->request(query: 'kind=quick')->expectBody('quick');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
client answered before the work ended: yes
work not finished yet: yes
other request served meanwhile: yes
work finished: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-finish-request.worker.src.php');
@unlink(__DIR__ . '/worker-async-finish-request.marker');
?>
