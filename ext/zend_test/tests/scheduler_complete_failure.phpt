--TEST--
Scheduler: a fatal error in a shutdown function marks the script unsafe to reuse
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
        error_reporting(E_ALL & ~E_DEPRECATED);
        register_shutdown_function(function () { trigger_error("fatal in a shutdown function", E_USER_ERROR); });
    } else {
        zend_test_scheduler_wait(10);
    }
}, 2);
var_dump($r['events'], $r['unsafe']);
?>
--EXPECTF--
Fatal error: fatal in a shutdown function in %s on line %d
array(3) {
  [0]=>
  string(8) "finish 0"
  [1]=>
  string(8) "finish 1"
  [2]=>
  string(10) "drained -1"
}
int(1)
