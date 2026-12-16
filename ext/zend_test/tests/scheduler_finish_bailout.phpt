--TEST--
Scheduler: a bailout out of finish() does not leave the main context unable to wait for a writable descriptor
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$r = zend_test_scheduler_probe(function () {
    zend_test_scheduler_wait(10);
}, 1, 0, true);
var_dump($r['events'], $r['bailed_out']);
// a wait on a pipe that is full really waits (300 ms), as the flag of finish() is gone
var_dump($r['main_wait_ms'] >= 250);
?>
--EXPECT--
array(1) {
  [0]=>
  string(8) "finish 0"
}
bool(true)
bool(true)
