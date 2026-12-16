--TEST--
Scheduler: a wait for a writable descriptor while a request finishes fails with ETIMEDOUT at once
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
// nothing can wait while a request is finished in the main context: the wait is refused with an
// error. A result of 0, a timeout, is what a caller that waits for the whole time asks again about.
$r = zend_test_scheduler_probe(function () {
    zend_test_scheduler_wait(10);
}, 1, 0, false, 2);
var_dump($r['events']);
var_dump($r['finish_wait_result']);
var_dump($r['finish_wait_timed_out']);
var_dump($r['finish_wait_ms'] < 1000);
?>
--EXPECT--
array(2) {
  [0]=>
  string(8) "finish 0"
  [1]=>
  string(10) "drained -1"
}
int(-1)
bool(true)
bool(true)
