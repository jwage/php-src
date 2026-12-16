--TEST--
Scheduler: a request that expires inside a nested zend_try and waits again does not hold the others up
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$r = zend_test_scheduler_probe(function () {
    if (zend_test_scheduler_request() == 0) {
        // the bailout that ends the first wait is caught by a zend_try of the code that
        // waits, which goes on and waits again
        zend_test_scheduler_wait(30000, 2);
    } else {
        zend_test_scheduler_wait(500);
    }
}, 2, 1);
var_dump($r['events'], $r['unsafe']);
// the second wait is not a poll of 30 seconds
var_dump($r['elapsed_ms'] < 5000);
?>
--EXPECT--
array(4) {
  [0]=>
  string(8) "finish 1"
  [1]=>
  string(9) "expired 0"
  [2]=>
  string(8) "finish 0"
  [3]=>
  string(10) "drained -1"
}
int(1)
bool(true)
