--TEST--
FPM: worker mode - the scheduler is the IO provider of the thread, another provider is refused (worker.concurrency)
--SKIPIF--
<?php
include "skipif.inc";
if (!extension_loaded('zend_test')) die("skip zend_test required");
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-hook-owner.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// another runtime installed its IO provider before the scheduler starts: the scheduler must
// not replace it (two providers would suspend the same request their own way), it says so
zend_test_ioa_provider_install();
$refused = null;
try {
    php_worker_handle_request(function () {
        echo 'must not run';
    });
} catch (Error $e) {
    $refused = $e->getMessage();
}
fwrite(fopen('php://stderr', 'w'), 'REFUSED: ' . $refused . ' OWNER: ' . zend_test_ioa_owner() . "\n");

// the foreign runtime goes away: now the scheduler can have it
zend_test_ioa_provider_uninstall();

while (php_worker_handle_request(function () {
    $start = hrtime(true);
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    usleep(300000);
    // somebody else asks for a provider while requests run side by side
    $late = zend_test_ioa_provider_install();
    $set = zend_test_io_provider_install();
    echo json_encode([
        'id' => $_GET['id'], 'start' => $start, 'end' => hrtime(true),
        'owner' => zend_test_ioa_owner(), 'late' => $late, 'set' => $set,
        'can_yield' => zend_test_ioa_can_yield(),
    ]);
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
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest([
    ['query' => 'id=1'], ['query' => 'id=2'], ['query' => 'id=3'], ['query' => 'id=4'],
], readTimeout: 10000);
$results = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);

echo 'owner while serving: ', implode(',', array_unique(array_column($results, 'owner'))), "\n";
echo 'late install through the additions refused: ', array_unique(array_column($results, 'late')) === [false] ? 'yes' : 'no', "\n";
echo 'plain install refused: ', array_unique(array_column($results, 'set')) === [false] ? 'yes' : 'no', "\n";
echo 'the requests can yield: ', implode(',', array_map('intval', array_unique(array_column($results, 'can_yield')))), "\n";
echo 'overlapped: ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";

$tester->expectLogWarning('child \d+ said into stderr: "REFUSED: Requests cannot run side by side: the IO provider is owned by zend_test_additions, not by the scheduler OWNER: zend_test_additions"', 'unconfined');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECTF--
owner while serving: php_scheduler
late install through the additions refused: yes
plain install refused: yes
the requests can yield: 1
overlapped: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-hook-owner.worker.src.php');
?>
