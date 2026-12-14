--TEST--
Scheduler: code that drops the exception of a failed wait and waits again fails at once, each time
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$r = zend_test_scheduler_probe(function () {
    // the first wait fails and the exception is dropped (cleared) by code that goes on:
    // the second wait of the aborted request fails at once too, with the exception pending
    zend_test_scheduler_wait(30000, 2);
    echo "not reached\n";
}, 1, 1);
var_dump($r['events'], $r['unsafe']);
// not a poll of 30 seconds
var_dump($r['elapsed_ms'] < 5000);
?>
--EXPECT--
array(3) {
  [0]=>
  string(9) "expired 0"
  [1]=>
  string(8) "finish 0"
  [2]=>
  string(10) "drained -1"
}
int(1)
bool(true)
