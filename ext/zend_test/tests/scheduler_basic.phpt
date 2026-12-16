--TEST--
Scheduler: requests that wait let each other run, and finish in the order their waits end
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$r = zend_test_scheduler_probe(function () {
    $n = zend_test_scheduler_request();
    zend_test_scheduler_wait(100 * (3 - $n));
}, 3);
var_dump($r['events'], $r['unsafe'], $r['bailed_out']);
var_dump(zend_test_scheduler_request());
?>
--EXPECT--
array(4) {
  [0]=>
  string(8) "finish 2"
  [1]=>
  string(8) "finish 1"
  [2]=>
  string(8) "finish 0"
  [3]=>
  string(10) "drained -1"
}
int(0)
bool(false)
int(-1)
