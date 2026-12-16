--TEST--
FPM: worker mode - libxml_use_internal_errors() and the libxml error list belong to one request
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('dom')) die("skip Linux with dom"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-libxml.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $internal = $_GET['kind'] === 'internal';
    if ($internal) {
        libxml_use_internal_errors(true);
    }
    usleep($internal ? 400000 : 100000);
    $warnings = 0;
    set_error_handler(function () use (&$warnings) { $warnings++; return true; });
    $dom = new DOMDocument();
    $dom->loadXML('<broken');
    restore_error_handler();
    echo $_GET['kind'], ': internal=', (int) libxml_use_internal_errors(), ' errors=', count(libxml_get_errors()), ' warnings=', $warnings > 0 ? 'yes' : 'no';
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

$responses = $tester->multiRequest([['query' => 'kind=internal'], ['query' => 'kind=plain']], readTimeout: 10000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody())), "\n";
}

// and the next request starts from the defaults
$tester->request(query: 'kind=plain')->expectBody('plain: internal=0 errors=0 warnings=yes');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
internal: internal=1 errors=1 warnings=no
plain: internal=0 errors=0 warnings=yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-libxml.worker.src.php');
?>
