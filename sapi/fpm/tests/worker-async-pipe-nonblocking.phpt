--TEST--
FPM: worker mode - fread() on a pipe set non-blocking returns at once instead of waiting for data
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-pipe-nonblocking.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $process = proc_open(['sleep', '3'], [1 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    $start = hrtime(true);
    $data = fread($pipes[1], 100);
    $took = (hrtime(true) - $start) / 1e9;
    proc_terminate($process);
    echo var_export($data, true), ' quickly: ', $took < 1 ? 'yes' : 'no', "\n";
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

echo $tester->request()->getBody(), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
'' quickly: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-pipe-nonblocking.worker.src.php');
?>
