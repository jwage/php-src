--TEST--
Scheduler: max_execution_time is still a fatal error of the request that computes too long, it does not go through a wait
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
$r = zend_test_scheduler_probe(function () {
    ini_set('max_execution_time', 1);
    register_shutdown_function(function () { L("shutdown"); zend_test_scheduler_wait(10); L("shutdown waited"); });
    if (zend_test_scheduler_request() == 0) {
        while (true) {}
    }
    zend_test_scheduler_wait(1500);
    L("finished");
}, 2);
echo "\n";
var_dump($r['events'], $r['unsafe']);
var_dump($log);
?>
--EXPECTF--
Fatal error: Maximum execution time of 1 second exceeded in %s on line %d
%Aarray(3) {
  [0]=>
  string(8) "finish 0"
  [1]=>
  string(8) "finish 1"
  [2]=>
  string(10) "drained -1"
}
int(1)
array(2) {
  [0]=>
  array(2) {
    [0]=>
    string(8) "shutdown"
    [1]=>
    string(15) "shutdown waited"
  }
  [1]=>
  array(3) {
    [0]=>
    string(8) "finished"
    [1]=>
    string(8) "shutdown"
    [2]=>
    string(15) "shutdown waited"
  }
}
