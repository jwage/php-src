--TEST--
FPM: worker mode - max_input_time bounds all of the input of a request, and a slow body holds up nobody
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-max-input-time.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    echo isset($_POST['a']) ? 'form ' . $_POST['a'] : 'plain';
})) {
}
PHP);

$record = fn (int $type, string $data) => pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0) . $data;

/* a form request whose body arrives a byte at a time, $delay seconds apart; returns the response and the seconds it took */
$slowForm = function (FPM\Tester $tester, string $body, int $limit_s, int $delay) use ($record, $script) {
    $params = '';
    foreach ([
        'SCRIPT_FILENAME' => $script,
        'SCRIPT_NAME' => '/index.php',
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string) strlen($body),
    ] as $name => $value) {
        $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    }
    $socket = stream_socket_client('tcp://' . $tester->getAddr());
    $start = hrtime(true);
    fwrite($socket, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, ''));
    $meanwhile = null;
    for ($i = 0; $i < strlen($body); $i++) {
        if ($i === 1) {
            $t = hrtime(true);
            $meanwhile = $tester->request()->getBody() . ((hrtime(true) - $t) / 1e9 < 1 ? ' quickly' : ' slowly');
        }
        if (@fwrite($socket, $record(5, $body[$i])) === false) {
            break;
        }
        /* the wait ends when the server answers: that is when it gave up on the body */
        $read = [$socket];
        $write = $except = null;
        if (stream_select($read, $write, $except, $delay) > 0 || (hrtime(true) - $start) / 1e9 > $limit_s + 3) {
            break;
        }
    }
    $took = (hrtime(true) - $start) / 1e9;
    @fwrite($socket, $record(5, ''));
    $response = stream_get_contents($socket);
    fclose($socket);

    return [$response, $took, $meanwhile];
};

$run = function (string $ini, array $bodies) use ($script, $slowForm) {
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
$ini
EOT;
    $tester = new FPM\Tester($cfg);
    $tester->start();
    $tester->expectLogStartNotices();
    foreach ($bodies as $label => [$body, $delay]) {
        [$response, $took, $meanwhile] = $slowForm($tester, $body, 3, $delay);
        $status = preg_match('/Status: (\d+)/', $response, $m) ? $m[1] : '200';
        $ran = preg_match('/\r\n\r\n(form \d)/', $response, $m) ? $m[1] : 'not run';
        echo $label, ': ', $status, ', ', $ran, ', ', $took < 2 ? 'at once' : ($took > 2.5 && $took < 3.7 ? 'cut off at 3 s' : ($took > 3.7 && $took < 6.5 ? 'all of it sent' : 'long')), ', meanwhile ', $meanwhile, "\n";
    }
    $tester->terminate();
    $tester->close();
};

/* max_input_time 3: eleven bytes would take eleven seconds */
$run("php_admin_value[max_input_time] = 3\nphp_admin_value[display_errors] = 0", ['slow body' => ['a=1&b=2&c=3', 1], 'fast body' => ['a=1', 0]]);
/* -1 takes max_execution_time, 0 is no limit: the same slow body is read to its end */
$run("php_admin_value[max_input_time] = -1\nphp_admin_value[max_execution_time] = 0", ['unlimited' => ['a=1&b', 1]]);
/* -1 takes max_execution_time */
$run("php_admin_value[max_input_time] = -1\nphp_admin_value[max_execution_time] = 3\nphp_admin_value[display_errors] = 0", ['max_execution_time' => ['a=1&b=2&c=3', 1]]);

?>
Done
--EXPECT--
slow body: 500, not run, cut off at 3 s, meanwhile plain quickly
fast body: 200, form 1, at once, meanwhile plain quickly
unlimited: 200, form 1, all of it sent, meanwhile plain quickly
max_execution_time: 500, not run, cut off at 3 s, meanwhile plain quickly
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-max-input-time.worker.src.php');
?>
