--TEST--
FPM: worker mode - request state does not cross over between overlapping requests
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-isolation.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
class Counter { public static int $served = 0; }
set_error_handler(fn () => false);
date_default_timezone_set('Europe/Paris');
$boot_handler = set_error_handler(null);
set_error_handler($boot_handler);

while (php_worker_handle_request(function () {
    Counter::$served++;
    if ($_GET['who'] === 'slow') {
        usleep(400000);
        header('X-Slow: yes');
        echo json_encode([
            'get' => $_GET,
            'x_check' => $_SERVER['HTTP_X_CHECK'],
            'filter_get' => filter_input(INPUT_GET, 'who'),
            'filter_server' => filter_input(INPUT_SERVER, 'HTTP_X_CHECK'),
            'precision' => ini_get('precision'),
            'timezone' => date_default_timezone_get(),
            'json_error' => json_last_error(),
            'preg_error' => preg_last_error(),
            'error_handler_is_boot' => set_error_handler(null) === null ? 'none' : 'set',
            'post' => $_POST,
        ]);
        return;
    }
    // the fast request changes everything it can
    ini_set('precision', '3');
    date_default_timezone_set('Asia/Tokyo');
    set_error_handler(fn () => true);
    set_exception_handler(fn () => null);
    @json_decode('{');
    @preg_match('/(?:\D+|<\d+>)*[!?]/', 'foobar foobar foobar');
    header('X-Fast: yes');
    http_response_code(404);
    usleep(100000);
    echo 'fast done ', Counter::$served;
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

[$slow, $fast] = $tester->multiRequest([
    ['query' => 'who=slow', 'headers' => ['HTTP_X_CHECK' => 'slow-header']],
    ['query' => 'who=fast', 'headers' => ['HTTP_X_CHECK' => 'fast-header'], 'delay' => 100000],
], readTimeout: 10000);

$slow->expectHeader('X-Slow', 'yes')->expectNoHeader('X-Fast')->expectStatus(null);
$fast->expectHeader('X-Fast', 'yes')->expectNoHeader('X-Slow')->expectStatus('404 Not Found');
echo $fast->getBody(), "\n";
$state = json_decode($slow->getBody(), true);
ksort($state);
foreach ($state as $key => $value) {
    echo $key, ': ', json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
}

// and the next request starts from what the script configured
$next = $tester->request(query: 'who=slow', headers: ['HTTP_X_CHECK' => 'again']);
$next = json_decode($next->getBody(), true);
echo 'next: ', json_encode([$next['precision'], $next['timezone'], $next['x_check']], JSON_UNESCAPED_SLASHES), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
fast done 2
error_handler_is_boot: "set"
filter_get: "slow"
filter_server: "slow-header"
get: {"who":"slow"}
json_error: 0
post: []
precision: "14"
preg_error: 0
timezone: "Europe/Paris"
x_check: "slow-header"
next: ["14","Europe/Paris","again"]
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-isolation.worker.src.php');
?>
