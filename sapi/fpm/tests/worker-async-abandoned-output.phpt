--TEST--
FPM: worker mode - the output of a request ended by request_terminate_timeout is dropped and does not affect the next requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-abandoned-output.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    // every request has an output handler that holds what is echoed until the end
    ob_start(function (string $buffer) {
        return '[' . $buffer . ']';
    });
    echo 'echoed ', $_GET['who'];
    if ($_GET['who'] === 'waits') {
        // the handler, a destructor and a shutdown function all write while the request is torn down
        register_shutdown_function(function () {
            echo ' shutdown-output';
        });
        $object = new class {
            public function __destruct()
            {
                echo ' destructor-output';
            }
        };
        sleep(30);
    }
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

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

[$waits] = $tester->multiRequest([['query' => 'who=waits']], readTimeout: 15000);
$body = (string) $waits->getBody();
echo 'aborted request, nothing of its output sent: ', preg_match('/echoed|shutdown|destructor|\[/', $body) ? 'no: ' . $body : 'yes', "\n";
// the next requests print through the same output handler, on the same worker
for ($n = 0; $n < 3; $n++) {
    echo $tester->request(query: "who=next$n")->getBody(), "\n";
}

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
aborted request, nothing of its output sent: yes
[echoed next0]
[echoed next1]
[echoed next2]
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-abandoned-output.worker.src.php');
?>
