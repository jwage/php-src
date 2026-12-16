--TEST--
FPM: worker mode - a client that connects and sends nothing does not hold up other requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-silent-client.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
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
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$silent = stream_socket_client("tcp://" . $tester->getAddr());
$start = hrtime(true);
$tester->request()->expectBody('served');
echo 'answered while a client stayed silent: ', (hrtime(true) - $start) / 1e9 < 2 ? 'yes' : 'no', "\n";
fclose($silent);

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
answered while a client stayed silent: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-silent-client.worker.src.php');
?>
