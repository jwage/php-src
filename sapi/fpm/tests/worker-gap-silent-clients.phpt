--TEST--
FPM: worker mode - silent clients: fewer than worker.concurrency do not hold requests up, that many occupy every slot until they close (same as pm.max_children silent clients in classic mode)
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-gap-silent-clients.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    echo 'served';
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

$conn = fn () => stream_socket_client('tcp://' . $tester->getAddr());
$valid = function (): string {
    $record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    return $record(1, pack('nCx5', 1, 0)) . $record(4, $pair('SCRIPT_FILENAME', '/x.php') . $pair('REQUEST_METHOD', 'GET')) . $record(4, '') . $record(5, '');
};
$ask = function (float $wait) use ($conn, $valid) {
    $socket = $conn();
    fwrite($socket, $valid());
    stream_set_timeout($socket, (int) $wait, (int) (fmod($wait, 1) * 1e6));
    return $socket;
};
$answered = fn ($socket) => str_contains((string) stream_get_contents($socket), 'served');

$silent = [];
for ($i = 0; $i < 3; $i++) {
    $silent[] = $conn();
}
usleep(300000);
echo '3 silent clients, concurrency 4: valid request ', $answered($ask(3)) ? 'answered' : 'NOT answered', "\n";

$silent[] = $conn();
usleep(300000);
$waiting = $ask(2);
echo '4 silent clients, concurrency 4: valid request ', $answered($waiting) ? 'answered' : 'not answered in 2 s', "\n";

/* the request that waited is still queued: it is answered as soon as a slot frees */
fclose(array_pop($silent));
stream_set_timeout($waiting, 5);
echo 'after one silent client closed: queued request ', $answered($waiting) ? 'answered' : 'NOT answered', "\n";

foreach ($silent as $s) {
    fclose($s);
}
echo 'all closed: valid request ', $answered($ask(3)) ? 'answered' : 'NOT answered', "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
3 silent clients, concurrency 4: valid request answered
4 silent clients, concurrency 4: valid request not answered in 2 s
after one silent client closed: queued request answered
all closed: valid request answered
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-gap-silent-clients.worker.src.php');
?>
