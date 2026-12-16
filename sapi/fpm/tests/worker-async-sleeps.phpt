--TEST--
FPM: worker mode - every way of sleeping or waiting lets the other requests run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler here"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-sleeps.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    switch ($_GET['how']) {
        case 'sleep':
            sleep(1);
            break;
        case 'usleep':
            usleep(900000);
            break;
        case 'nanosleep':
            time_nanosleep(0, 900000000);
            break;
        case 'until':
            time_sleep_until(microtime(true) + 0.9);
            break;
        case 'select':
            $r = [fopen('php://memory', 'r')];
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $r = [$pair[0]];
            $w = $e = null;
            stream_select($r, $w, $e, 0, 900000);
            break;
    }
    echo $_GET['how'];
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
worker.concurrency = 8
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$hows = ['sleep', 'usleep', 'nanosleep', 'until', 'select'];
$start = hrtime(true);
$responses = $tester->multiRequest(array_map(fn ($h) => ['query' => "how=$h"], $hows), readTimeout: 20000);
$elapsed = (hrtime(true) - $start) / 1e9;

foreach ($responses as $i => $r) {
    echo $hows[$i], ': ', preg_match('/' . $hows[$i] . '/', $r->getBody()) ? 'ok' : 'FAILED', "\n";
}
echo 'ran together (one second of sleeping, not five): ', $elapsed < 3.0 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
sleep: ok
usleep: ok
nanosleep: ok
until: ok
select: ok
ran together (one second of sleeping, not five): yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-sleeps.worker.src.php');
?>
