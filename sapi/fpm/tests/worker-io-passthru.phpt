--TEST--
FPM: worker mode - readfile() does not map the file, so a file truncated while a slow client reads it ends the response cleanly
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-io-passthru.worker.src.php';
$big = __DIR__ . '/worker-io-passthru.big';
// sparse: far more than the socket buffers hold
$f = fopen($big, 'w');
ftruncate($f, 256 * 1024 * 1024);
fclose($f);
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    switch (\$_GET['who']) {
        case 'send':
            // a client that does not read keeps this request waiting inside the output
            \$r = readfile('$big');
            file_put_contents('$big.done', "finished \$r aborted=" . connection_aborted() . ' ');
            break;
        case 'truncate':
            file_put_contents('$big', '');
            echo 'truncated';
            break;
        default:
            echo 'quick';
    }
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

$record = fn (int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;
$params = '';
foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET', 'QUERY_STRING' => 'who=send'] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

/* asks for the file and does not read the response for a while */
$slow = stream_socket_client('tcp://' . $tester->getAddr());
fwrite($slow, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));
usleep(500000);

echo $tester->request('who=truncate')->getBody(), "\n";

/* now it reads what is left */
stream_set_timeout($slow, 10);
while (!feof($slow) && ($chunk = fread($slow, 1 << 20)) !== false && $chunk !== '') {
}
fclose($slow);
/* the request must end normally, with the bytes it could still read, not as an aborted connection */
$done = @file_get_contents($big . '.done') ?: 'nodone';
echo preg_match('/^finished (\d+) aborted= /', $done, $m) && $m[1] < 256 * 1024 * 1024 ? 'ended cleanly' : "not clean: $done", "\n";

echo $tester->request('who=quick')->getBody(), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
truncated
ended cleanly
quick
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-passthru.worker.src.php');
@unlink(__DIR__ . '/worker-io-passthru.big');
@unlink(__DIR__ . '/worker-io-passthru.big.done');
