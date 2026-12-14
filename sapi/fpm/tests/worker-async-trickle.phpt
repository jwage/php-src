--TEST--
FPM: worker mode - a client that sends its request headers a byte at a time is cut off
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-trickle.worker.src.php';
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
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$record = fn (int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
$params = '';
foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET'] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}
$bytes = $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '');

$socket = stream_socket_client('tcp://' . $tester->getAddr());
fwrite($socket, $bytes[0]);
usleep(500000);
$t = hrtime(true);
$meanwhile = $tester->request()->getBody();
echo 'meanwhile: ', $meanwhile, ', quickly: ', (hrtime(true) - $t) / 1e9 < 2 ? 'yes' : 'no', "\n";

$start = hrtime(true);
$cut = false;
for ($i = 1; $i < strlen($bytes) && (hrtime(true) - $start) / 1e9 < 20; $i++) {
    if (@fwrite($socket, $bytes[$i]) === false) {
        $cut = true;
        break;
    }
    sleep(1);
    stream_set_blocking($socket, false);
    if (feof($socket)) {
        $cut = true;
        break;
    }
    stream_set_blocking($socket, true);
}
fclose($socket);
echo 'cut off: ', $cut ? 'yes' : 'no', "\n";
echo 'in time: ', (hrtime(true) - $start) / 1e9 < 16 ? 'yes' : 'no', "\n";
echo 'after: ', $tester->request()->getBody(), "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
meanwhile: served, quickly: yes
cut off: yes
in time: yes
after: served
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-trickle.worker.src.php');
?>
