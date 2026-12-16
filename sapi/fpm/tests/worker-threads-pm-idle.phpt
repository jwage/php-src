--TEST--
FPM: worker mode - a child with several threads that runs requests side by side reports itself idle, so pm = ondemand reaps it and pm = dynamic trims to pm.max_spare_servers
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-threads-pm-idle.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep($_GET['ms'] * 1000);
    echo 'ok';
})) {
}
PHP);

function open_request(string $address, string $query)
{
    $record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    $client = stream_socket_client("tcp://$address");
    $params = $pair('SCRIPT_FILENAME', '/x.php') . $pair('REQUEST_METHOD', 'GET') . $pair('QUERY_STRING', $query)
        . $pair('SERVER_PROTOCOL', 'HTTP/1.1') . $pair('REQUEST_URI', '/x.php?' . $query);
    fwrite($client, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    stream_set_timeout($client, 20);

    return $client;
}

function children(int $master): int
{
    return count(array_filter(explode("\n", (string) shell_exec("pgrep -P $master"))));
}

function run(string $pm, string $pmConfig, int $expectedAfter, bool $silent = false): void
{
    global $script;
    $cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
pid = {{FILE:PID}}
[unconfined]
listen = {{ADDR}}
pm = $pm
$pmConfig
catch_workers_output = yes
worker.script = $script
worker.concurrency = 3
worker.threads = 2
EOT;
    $tester = new FPM\Tester($cfg);
    $tester->start();
    $tester->expectLogStartNotices();
    $master = $tester->getPid();

    if ($silent) {
        /* a connection that sends nothing is closed by the child after five seconds, which is no request:
         * the child is idle again then */
        $client = stream_socket_client('tcp://' . $tester->getAddr());
        for ($i = 0; $i < 50 && children($master) < 1; $i++) {
            usleep(100000);
        }
        for ($i = 0; $i < 300 && children($master) > $expectedAfter; $i++) {
            usleep(100000);
        }
        echo "$pm: children after a silent connection was closed: ", children($master), " (expected $expectedAfter)\n";
        $tester->terminate();
        $tester->close();
        return;
    }

    $clients = [];
    for ($i = 0; $i < 12; $i++) {
        $clients[] = open_request($tester->getAddr(), 'ms=1500');
    }
    $answered = 0;
    foreach ($clients as $c) {
        $answered += str_contains(stream_get_contents($c), 'ok') ? 1 : 0;
    }
    echo "$pm: answered $answered of 12; children after the burst: ", children($master) > 1 ? 'several' : 'one or none', "\n";

    for ($i = 0; $i < 100 && children($master) > $expectedAfter; $i++) {
        usleep(100000);
    }
    echo "$pm: children after the burst: ", children($master), " (expected $expectedAfter)\n";

    $tester->terminate();
    $tester->close();
}

run('ondemand', "pm.max_children = 4\npm.process_idle_timeout = 1", 0);
run('dynamic', "pm.max_children = 4\npm.start_servers = 1\npm.min_spare_servers = 1\npm.max_spare_servers = 2", 2);
run('ondemand', "pm.max_children = 4\npm.process_idle_timeout = 1", 0, true);

?>
Done
--EXPECT--
ondemand: answered 12 of 12; children after the burst: several
ondemand: children after the burst: 0 (expected 0)
dynamic: answered 12 of 12; children after the burst: several
dynamic: children after the burst: 2 (expected 2)
ondemand: children after a silent connection was closed: 0 (expected 0)
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-pm-idle.worker.src.php');
?>
