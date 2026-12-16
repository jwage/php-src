--TEST--
FPM: worker mode - php_value[extension] is refused with threads, a module is loaded once for the process
--SKIPIF--
<?php include "skipif.inc"; if (!ZEND_THREAD_SAFE) die("skip needs a ZTS build"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-threads-ini-extension.worker.src.php';
file_put_contents($script, "<?php\nwhile (php_worker_handle_request(function () { echo 'x'; })) {\n}\n");

$template = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
worker.script = $script
EOT;

$tester = new FPM\Tester($template . "\nworker.threads = 2\nphp_value[extension] = sockets");
$tester->testConfig(true, '/php_value\[extension\] is not supported with worker\.threads > 1/');
$tester = new FPM\Tester($template . "\nworker.threads = 2\nphp_admin_value[extension] = sockets");
$tester->testConfig(true, '/php_admin_value\[extension\] is not supported with worker\.threads > 1/');
// a single thread loads it as before
$tester = new FPM\Tester($template . "\nworker.threads = 1\nphp_value[extension] = sockets");
var_dump($tester->testConfig(true));

?>
Done
--EXPECT--
NULL
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-ini-extension.worker.src.php');
?>
