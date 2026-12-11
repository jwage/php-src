--TEST--
FPM: worker mode - a request with a started session, open or closed, does not give way, one that only mentions $_SESSION does
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-session.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (fpm_handle_request(function () {
    $start = hrtime(true);
    if ($_GET['kind'] === 'session') {
        session_start(['save_path' => sys_get_temp_dir()]);
        usleep(300000);
        session_abort();
    } elseif ($_GET['kind'] === 'closed') {
        // the id and $_SESSION stay in place after this, another request must not see them
        session_start(['save_path' => sys_get_temp_dir()]);
        $_SESSION['user'] = 'someone';
        session_write_close();
        usleep(300000);
    } else {
        // declares the variable, as frameworks do, without starting a session
        $_SESSION = [];
        usleep(300000);
    }
    echo json_encode(['start' => $start, 'end' => hrtime(true)]);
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

foreach (['session', 'closed', 'declared'] as $kind) {
    $responses = $tester->multiRequest([['query' => "kind=$kind"], ['query' => "kind=$kind"]], readTimeout: 10000);
    $times = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);
    $overlapped = max(array_column($times, 'start')) < min(array_column($times, 'end'));
    echo $kind, ': ', $overlapped ? 'overlapped' : 'one after the other', "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
session: one after the other
closed: one after the other
declared: overlapped
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-session.worker.src.php');
?>
