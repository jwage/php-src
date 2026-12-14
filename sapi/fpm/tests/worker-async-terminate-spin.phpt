--TEST--
FPM: worker mode - request_terminate_timeout ends a child whose request never gives way
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

/* The child ends a request that waits too long itself, but a request that computes
 * for ever does not let it look: the master has to end the child, as it does
 * without worker.concurrency. */
$script = __DIR__ . '/worker-async-terminate-spin.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    switch ($_GET['who']) {
        case 'spins':
            while (true) {
            }
        case 'waits':
            usleep(2500000);
            break;
    }
    echo 'done ', getmypid();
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
worker.concurrency = 3
request_terminate_timeout = 2
php_admin_value[max_execution_time] = 0
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

function send_request(string $address, string $query)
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

preg_match('/done (\d+)/', $tester->request(query: 'who=first')->getBody(), $m);
$pid = (int) $m[1];

$start = hrtime(true);
$waits = send_request($tester->getAddr(), 'who=waits');
usleep(200000);
$spins = send_request($tester->getAddr(), 'who=spins');
echo 'request that spins: ', preg_match('/done/', stream_get_contents($spins)) ? 'answered' : 'dropped', "\n";
echo 'request that waits: ', preg_match('/done/', stream_get_contents($waits)) ? 'answered' : 'dropped', "\n";
echo 'ended in time: ', (hrtime(true) - $start) / 1e9 < 10 ? 'yes' : 'no', "\n";

$answer = '';
for ($i = 0; $i < 50 && !preg_match('/done (\d+)/', $answer, $m); $i++) {
    usleep(100000);
    $answer = @stream_get_contents(send_request($tester->getAddr(), 'who=after'));
}
echo isset($m[1]) && (int) $m[1] !== $pid ? "a new child serves requests\n" : "no new child\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
request that spins: dropped
request that waits: dropped
ended in time: yes
a new child serves requests
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-terminate-spin.worker.src.php');
?>
