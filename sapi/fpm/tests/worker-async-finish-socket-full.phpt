--TEST--
FPM: worker mode - ending a request whose client does not read does not hold up the others
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

/* A request that ends with an error is finished by the scheduler, outside its own
 * fiber, where it cannot wait for a client that does not take what it is sent: the
 * connection is dropped at once. The other requests must not be held up meanwhile
 * (a wait that is not a wait spins until its timeout has passed). The response is
 * made to end where the socket buffer has just become full, see
 * worker-async-large-response.phpt. */
$script = __DIR__ . '/worker-async-finish-socket-full.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $size = (int) $_GET['size'];
    $chunk = str_repeat('0123456789abcdef', 64);
    for ($sent = 0; $sent + strlen($chunk) <= $size; $sent += strlen($chunk)) {
        echo $chunk;
    }
    echo substr($chunk, 0, $size - $sent);
    if (isset($_GET['fail'])) {
        throw new Exception('fail');
    }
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

function connect($tester, $record, string $script, int $size, string $query = '')
{
    $params = '';
    foreach (['SCRIPT_FILENAME' => $script, 'SCRIPT_NAME' => '/index.php', 'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => 'size=' . $size . $query] as $name => $value) {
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

/* ends in an error with the buffer full and data left to send */
$size = strlen($taken) - $headers + 100;
$stuck = connect($tester, $record, $script, $size, '&fail=1');
usleep(500000);

$start = hrtime(true);
$socket = connect($tester, $record, $script, 5);
[$stdout, $ended] = parse(stream_get_contents($socket));
fclose($socket);
echo 'meanwhile: ', substr($stdout, -5), $ended ? ', ended' : ', not ended', "\n";
echo 'quickly: ', (hrtime(true) - $start) / 1e9 < 3 ? 'yes' : 'no', "\n";
fclose($stuck);

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
filled: yes
meanwhile: 01234, ended
quickly: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-finish-socket-full.worker.src.php');
?>
