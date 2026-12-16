--TEST--
FPM: worker mode - a response that fills the socket buffer arrives complete, with its end record
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

/* The last, partial block of a response and the end record of the request are
 * sent when the request is finished, after its output was handed to the client.
 * If the client has not taken what was sent before, the socket buffer is full
 * right then, and the rest must still arrive.
 *
 * To hit that every time, a first request finds how much the socket takes while the
 * client does not read: the response is made to end where the buffer has just
 * become full, with a partial block (which is not sent before the end) after it. */
$script = __DIR__ . '/worker-async-large-response.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $size = (int) $_GET['size'];
    $chunk = str_repeat('0123456789abcdef', 64);
    for ($sent = 0; $sent + strlen($chunk) <= $size; $sent += strlen($chunk)) {
        echo $chunk;
    }
    echo substr($chunk, 0, $size - $sent);
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR:UDS}}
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

function connect($tester, $record, string $script, int $size)
{
    $params = '';
    foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => 'size=' . $size] as $name => $value) {
        $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    }

    $socket = stream_socket_client('unix://' . $tester->getAddr('uds'));
    stream_set_timeout($socket, 10);
    fwrite($socket, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));

    return $socket;
}

/* the STDOUT data and whether the end record is in the FastCGI records */
function parse(string $buffer): array
{
    $stdout = '';
    $ended = false;
    while (strlen($buffer) >= 8) {
        $header = unpack('Cversion/Ctype/nid/nlength/Cpadding', $buffer);
        $total = 8 + $header['length'] + $header['padding'];
        if (strlen($buffer) < $total) {
            break;
        }
        if ($header['type'] === 6) {
            $stdout .= substr($buffer, 8, $header['length']);
        } elseif ($header['type'] === 3) {
            $ended = true;
        }
        $buffer = substr($buffer, $total);
    }

    return [$stdout, $ended];
}

/* what the socket takes while nobody reads */
$socket = connect($tester, $record, $script, 64 * 1024 * 1024);
usleep(500000);
stream_set_blocking($socket, false);
stream_set_read_buffer($socket, 0);
[$taken, $ended] = parse((string) fread($socket, 16 * 1024 * 1024));
fclose($socket);
$headers = strpos($taken, "\r\n\r\n") + 4;
echo 'filled: ', strlen($taken) > 64 * 1024 && !$ended ? 'yes' : 'no', "\n";

foreach ([100, 4000] as $partial) {
    $size = strlen($taken) - $headers + $partial;
    $socket = connect($tester, $record, $script, $size);
    usleep(500000);
    $data = '';
    while (!feof($socket) && ($chunk = fread($socket, 65536)) !== false && $chunk !== '') {
        $data .= $chunk;
        [, $ended] = parse($data);
        if ($ended) {
            break;
        }
    }
    fclose($socket);
    [$stdout, $ended] = parse($data);
    echo 'complete: ', strlen($stdout) - strpos($stdout, "\r\n\r\n") - 4 === $size ? 'yes' : 'no (' . (strlen($stdout) - strpos($stdout, "\r\n\r\n") - 4) . " of $size)", ', ended: ', $ended ? 'yes' : 'no', "\n";
}

/* the child still serves */
$socket = connect($tester, $record, $script, 5);
[$stdout, $ended] = parse(stream_get_contents($socket));
fclose($socket);
echo 'after: ', substr($stdout, -5), $ended ? ', ended' : ', not ended', "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
filled: yes
complete: yes, ended: yes
complete: yes, ended: yes
after: 01234, ended
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-large-response.worker.src.php');
?>
