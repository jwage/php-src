--TEST--
FPM: worker mode - SIGKILL of one child among several: its requests are dropped, the siblings' requests still complete, the master respawns it
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-gap-child-killed-siblings.worker.src.php';
$started = __DIR__ . '/worker-gap-child-killed-siblings.started';
@unlink($started);
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    file_put_contents('$started', getmypid() . "\\n", FILE_APPEND | LOCK_EX);
    usleep(\$_GET['ms'] * 1000);
    echo 'done ', getmypid();
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
pid = {{FILE:PID}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 3
catch_workers_output = yes
worker.script = $script
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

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
function children(int $master): array
{
    $pids = array_map('intval', array_filter(explode("\n", (string) shell_exec("pgrep -P $master"))));
    sort($pids);
    return $pids;
}

$master = $tester->getPid();
for ($i = 0; $i < 50 && count(children($master)) < 3; $i++) {
    usleep(100000);
}
$before = children($master);
echo 'children at start: ', count($before), "\n";

/* 12 requests; keep adding until every child holds at least one */
$clients = [];
for ($round = 0; $round < 10; $round++) {
    for ($i = 0; $i < 4; $i++) {
        $clients[] = open_request($tester->getAddr(), 'ms=2500');
    }
    usleep(300000);
    $perPid = array_count_values(array_filter(explode("\n", (string) @file_get_contents($started))));
    if (count($perPid) >= 3) {
        break;
    }
}
echo 'every child holds requests: ', count($perPid) >= 3 ? 'yes' : 'NO', "\n";

$victim = array_key_first($perPid);
$victimStarted = $perPid[$victim];
exec("kill -9 $victim");

$answered = array_fill_keys(array_keys($perPid), 0);
$dropped = 0;
foreach ($clients as $client) {
    $data = stream_get_contents($client);
    if (preg_match('/done (\d+)/', $data, $m)) {
        $answered[(int) $m[1]]++;
    } else {
        $dropped++;
    }
}
$perPid = array_count_values(array_filter(explode("\n", (string) file_get_contents($started))));
$siblingsOk = true;
foreach ($before as $pid) {
    if ($pid != $victim) {
        $siblingsOk = $siblingsOk && $answered[$pid] === $perPid[$pid];
    }
}
echo 'victim answered nothing: ', $answered[$victim] === 0 ? 'yes' : 'NO', "\n";
echo 'victim requests dropped: ', $dropped === $victimStarted ? 'yes' : "NO ($dropped vs $victimStarted)", "\n";
echo 'every request a sibling started was answered: ', $siblingsOk ? 'yes' : 'NO', "\n";

/* the master replaces the child; the siblings keep their pids */
for ($i = 0; $i < 50 && count(children($master)) < 3; $i++) {
    usleep(100000);
}
$after = children($master);
echo 'children after: ', count($after), "\n";
echo 'siblings kept: ', count(array_intersect($before, $after)) === 2 ? 'yes' : 'NO', "\n";
echo 'victim gone: ', in_array($victim, $after) ? 'NO' : 'yes', "\n";
$tester->expectLogPattern('/exited on signal 9 \(SIGKILL\)/');

/* all three children (also the new one) take requests */
$seen = [];
for ($i = 0; $i < 30 && count($seen) < 3; $i++) {
    $c = [];
    for ($j = 0; $j < 4; $j++) {
        $c[] = open_request($tester->getAddr(), 'ms=50');
    }
    foreach ($c as $client) {
        if (preg_match('/done (\d+)/', stream_get_contents($client), $m)) {
            $seen[$m[1]] = true;
        }
    }
}
echo 'pids serving after respawn: ', count($seen), "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
children at start: 3
every child holds requests: yes
victim answered nothing: yes
victim requests dropped: yes
every request a sibling started was answered: yes
children after: 3
siblings kept: yes
victim gone: yes
pids serving after respawn: 3
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-gap-child-killed-siblings.worker.src.php');
@unlink(__DIR__ . '/worker-gap-child-killed-siblings.started');
?>
