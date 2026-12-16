--TEST--
Scheduler: a request aborted in a sleep, a select or a child's wait unwinds at once, the wait fails with the unwind exception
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
class D {
    function __construct(public string $name) {}
    function __destruct() { L("destruct $this->name"); }
}
$r = zend_test_scheduler_probe(function () {
    $d = new D("request " . zend_test_scheduler_request());
    try {
        switch (zend_test_scheduler_request()) {
        case 0:
            usleep(30000000);
            break;
        case 1:
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $read = [$pair[0]];
            $write = $except = null;
            stream_select($read, $write, $except, 30);
            break;
        case 2:
            $child = proc_open([PHP_BINARY, '-n', '-r', 'usleep(1500000);'], [], $pipes);
            proc_close($child);
            break;
        }
        L("not reached: after the wait");
    } catch (Throwable $e) {
        L("not reached: caught");
    } finally {
        L("not reached: finally");
    }
}, 3, 1);
var_dump($r['events'], $r['unsafe'], $r['elapsed_ms'] < 10000);
sort($log);
var_dump($log);
?>
--EXPECT--
array(7) {
  [0]=>
  string(9) "expired 0"
  [1]=>
  string(8) "finish 0"
  [2]=>
  string(9) "expired 1"
  [3]=>
  string(8) "finish 1"
  [4]=>
  string(9) "expired 2"
  [5]=>
  string(8) "finish 2"
  [6]=>
  string(10) "drained -1"
}
int(3)
bool(true)
array(3) {
  [0]=>
  string(21) "0: destruct request 0"
  [1]=>
  string(21) "1: destruct request 1"
  [2]=>
  string(21) "2: destruct request 2"
}
