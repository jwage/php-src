--TEST--
Scheduler: Timer, Any and WaitPid operations park the request, the others run meanwhile
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
if (!function_exists('proc_open')) die("skip proc_open is not available");
?>
--FILE--
<?php
$log = [];
function L($m) { global $log; $log[] = zend_test_scheduler_request() . ": $m"; }
$pair = null;
$r = zend_test_scheduler_probe(function () use (&$pair) {
    switch (zend_test_scheduler_request()) {
    case 0:
        // a Timer operation
        usleep(700000);
        L("slept");
        break;
    case 1:
        // an Any of a Poll on a socket and a Timer: ends when the other request writes
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $read = [$pair[0]];
        $write = $except = null;
        $n = stream_select($read, $write, $except, 30);
        L("select: $n");
        break;
    case 2:
        usleep(100000);
        fwrite($pair[1], "x");
        // a WaitPid operation on a child that outlasts the select above
        $child = proc_open([PHP_BINARY, '-n', '-r', 'usleep(300000);'], [], $pipes);
        L("started");
        proc_close($child);
        L("child ended");
        break;
    }
}, 3);
foreach ($log as $line) {
    echo $line, "\n";
}
// everything ran side by side: the sum of the waits is 1.1 s
var_dump($r['elapsed_ms'] < 1000);
?>
--EXPECT--
2: started
1: select: 1
2: child ended
0: slept
bool(true)
