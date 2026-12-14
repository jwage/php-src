--TEST--
FPM: worker mode - a request waiting to read from a pipe lets the others run, even the one that writes to it
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); if (!function_exists('posix_mkfifo')) die("skip posix required"); ?>
--FILE--
<?php

require_once "tester.inc";

$fifo = __DIR__ . '/worker-async-pipe-read.fifo';
@unlink($fifo);
posix_mkfifo($fifo, 0600);

$script = __DIR__ . '/worker-async-pipe-read.worker.src.php';
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    \$fifo = '$fifo';
    switch (\$_GET['who']) {
        case 'reader':
            \$f = fopen(\$fifo, 'r+');
            echo 'read: ', fread(\$f, 5);
            break;
        case 'writer':
            usleep(300000);
            file_put_contents(\$fifo, 'hello');
            echo 'written';
            break;
        default:
            echo 'quick';
    }
}) ) {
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
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest([['query' => 'who=reader'], ['query' => 'who=quick'], ['query' => 'who=writer']], readTimeout: 10000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody())), "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
read: hello
quick
written
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-pipe-read.worker.src.php');
@unlink(__DIR__ . '/worker-async-pipe-read.fifo');
?>
