--TEST--
FPM: worker mode - worker.threads needs worker.script and a count of at least 1, more than the maximum is lowered
--SKIPIF--
<?php include "skipif.inc"; if (!ZEND_THREAD_SAFE) die("skip needs a ZTS build"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-threads-config.worker.src.php';
file_put_contents($script, "<?php\nwhile (php_worker_handle_request(function () { echo 'x'; })) {\n}\n");

$template = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
EOT;

$tester = new FPM\Tester($template . "\nworker.threads = 4");
$tester->testConfig(true, '/worker\.threads = 4 needs worker\.script/');
$tester = new FPM\Tester($template . "\nworker.script = $script\nworker.threads = 0");
$tester->testConfig(true, '/worker\.threads must be at least 1, not 0/');
$tester = new FPM\Tester($template . "\nworker.script = $script\nworker.threads = -2");
$tester->testConfig(true, '/worker\.threads must be at least 1, not -2/');
/* a value above the maximum is lowered with a warning; the config is refused for another reason, so that the output is checked */
$tester = new FPM\Tester($template . "\nworker.script = $script\nworker.threads = 5000\nphp_value[extension] = none.so");
$tester->testConfig(true, ['/worker\.threads is limited to 1024, using that instead of 5000/', '/php_value\[extension\] is not supported with worker\.threads/']);
$tester = new FPM\Tester($template . "\nworker.script = $script\nworker.threads = 8");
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
@unlink(__DIR__ . '/worker-threads-config.worker.src.php');
?>
