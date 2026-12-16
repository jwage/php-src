--TEST--
Scheduler: an aborted request unwinds like exit(): catch and finally cannot take it, destructors run, later waits fail at once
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
class Waits {
    function __destruct() {
        // a wait made while the request unwinds fails at once, it does not park the request again
        L("destruct waits");
        zend_test_scheduler_wait(30000);
        L("not reached: destructor");
    }
}

$r = zend_test_scheduler_probe(function () {
    switch (zend_test_scheduler_request()) {
    case 0:
        $o = new O("r0");
        try {
            try {
                zend_test_scheduler_wait(30000);
                L("not reached: after the wait");
            } catch (Throwable $e) {
                L("caught");
                zend_test_scheduler_wait(30000);
            } finally {
                L("finally");
                zend_test_scheduler_wait(30000);
            }
        } catch (Throwable $e) {
            L("caught outside");
        }
        L("not reached: after the try");
        break;
    case 1:
        $w = new Waits;
        zend_test_scheduler_wait(30000);
        break;
    case 2:
        // the failed wait is ignored, and so is the exception: the next wait fails at once as well
        register_shutdown_function(function () { L("shutdown 1"); zend_test_scheduler_wait(30000); L("not reached: shutdown 1"); });
        register_shutdown_function(function () { L("not reached: shutdown 2"); });
        zend_test_scheduler_wait(30000, 1);
        break;
    }
}, 3, 1);
var_dump($r['events'], $r['unsafe'], $r['elapsed_ms'] < 5000);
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
  array(1) {
    [0]=>
    string(11) "destruct r0"
  }
  [1]=>
  array(1) {
    [0]=>
    string(14) "destruct waits"
  }
  [2]=>
  array(1) {
    [0]=>
    string(10) "shutdown 1"
  }
}
