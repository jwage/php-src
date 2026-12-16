--TEST--
Scheduler: a request aborted while it waits in a Fiber of its own, or with a suspended Fiber, unwinds through it
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$log = [];
function L($m) { global $log; $log[zend_test_scheduler_request()][] = $m; }
class O {
    function __construct(public string $name) {}
    function __destruct() { L("destruct $this->name"); }
}

$r = zend_test_scheduler_probe(function () {
    switch (zend_test_scheduler_request()) {
    case 0:
        $o = new O("request");
        $fiber = new Fiber(function () {
            $o = new O("fiber");
            try {
                zend_test_scheduler_wait(30000);
                L("not reached: after the wait");
            } catch (Throwable $e) {
                L("caught in the fiber");
            } finally {
                L("finally in the fiber");
            }
        });
        try {
            $fiber->start();
            L("not reached: after start()");
        } catch (Throwable $e) {
            L("caught around start()");
        } finally {
            L("finally around start()");
        }
        break;
    case 1:
        // a suspended fiber that is not waiting: it is destroyed with the request
        $fiber = new Fiber(function () {
            try {
                Fiber::suspend();
            } finally {
                L("finally of the suspended fiber");
            }
        });
        $fiber->start();
        zend_test_scheduler_wait(30000);
        break;
    }
}, 2, 1);
var_dump($r['events'], $r['elapsed_ms'] < 5000);
var_dump($log);
?>
--EXPECT--
array(5) {
  [0]=>
  string(9) "expired 0"
  [1]=>
  string(8) "finish 0"
  [2]=>
  string(9) "expired 1"
  [3]=>
  string(8) "finish 1"
  [4]=>
  string(10) "drained -1"
}
bool(true)
array(2) {
  [0]=>
  array(2) {
    [0]=>
    string(14) "destruct fiber"
    [1]=>
    string(16) "destruct request"
  }
  [1]=>
  array(1) {
    [0]=>
    string(30) "finally of the suspended fiber"
  }
}
