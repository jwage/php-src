--TEST--
FPM: worker mode - requests with sessions give way to each other and keep their own session data
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-session.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $start = hrtime(true);
    if ($_GET['kind'] === 'session') {
        session_start(['save_path' => sys_get_temp_dir()]);
        usleep(300000);
        session_abort();
    } elseif ($_GET['kind'] === 'data') {
        // $_SESSION and the session id belong to the request across a wait
        session_start(['save_path' => sys_get_temp_dir()]);
        $_SESSION['n'] = $_GET['n'];
        $id = session_id();
        usleep(300000);
        echo json_encode(['start' => $start, 'end' => hrtime(true), 'seen' => $_SESSION['n'], 'own_id' => $id === session_id(), 'status' => session_status()]);
        session_abort();
        return;
    } elseif ($_GET['kind'] === 'closed') {
        // the id and $_SESSION stay in place after this, another request must not see them
        session_start(['save_path' => sys_get_temp_dir()]);
        $_SESSION['user'] = 'someone';
        session_write_close();
        usleep(300000);
    } elseif ($_GET['kind'] === 'empty') {
        // frameworks do this without using sessions
        session_id('');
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

foreach (['session', 'closed', 'declared', 'empty'] as $kind) {
    $responses = $tester->multiRequest([['query' => "kind=$kind"], ['query' => "kind=$kind"]], readTimeout: 10000);
    $times = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);
    $overlapped = max(array_column($times, 'start')) < min(array_column($times, 'end'));
    echo $kind, ': ', $overlapped ? 'overlapped' : 'one after the other', "\n";
}

$responses = $tester->multiRequest([['query' => 'kind=data&n=a'], ['query' => 'kind=data&n=b']], readTimeout: 10000);
$data = array_map(fn ($response) => json_decode($response->getBody(), true), $responses);
echo 'data: ', json_encode(array_column($data, 'seen')), ' ids ', json_encode(array_column($data, 'own_id')), ' status ', json_encode(array_column($data, 'status')), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
session: overlapped
closed: overlapped
declared: overlapped
empty: overlapped
data: ["a","b"] ids [true,true] status [2,2]
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-session.worker.src.php');
?>
