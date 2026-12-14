--TEST--
FPM: worker mode - worker.threads above 1 is refused on a build without thread safety
--SKIPIF--
<?php include "skipif.inc"; if (ZEND_THREAD_SAFE) die("skip needs a build without ZTS"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-threads-nts.worker.src.php';
file_put_contents($script, "<?php\nwhile (php_worker_handle_request(function () { echo 'x'; })) {\n}\n");

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
worker.script = $script
worker.threads = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->testConfig(true, '/worker\.threads = 4 needs a PHP built with thread safety \(ZTS\)/');

?>
Done
--EXPECT--
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-nts.worker.src.php');
?>
