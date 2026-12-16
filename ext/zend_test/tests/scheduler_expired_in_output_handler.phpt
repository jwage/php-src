--TEST--
Scheduler: a request that expires while waiting in an output handler does not crash, the next one works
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
        // the request expires while it waits inside its output handler: the wait fails, the
        // handler is left cleanly, and what it would pass on is dropped, as when the
        // abort ended the wait in a bailout
        ob_start(function ($buffer) {
            zend_test_scheduler_wait(30000);
            return $buffer;
        });
        echo "buffered\n";
    } else {
        zend_test_scheduler_wait(300);
        ob_start();
        echo 'next';
        ob_end_clean();
        echo "request " . zend_test_scheduler_request() . " done\n";
    }
}, 4, 1);
var_dump($r['events'], $r['unsafe']);
var_dump($r['elapsed_ms'] < 5000);
?>
--EXPECT--
request 1 done
request 2 done
request 3 done
array(6) {
  [0]=>
  string(8) "finish 1"
  [1]=>
  string(8) "finish 2"
  [2]=>
  string(8) "finish 3"
  [3]=>
  string(9) "expired 0"
  [4]=>
  string(8) "finish 0"
  [5]=>
  string(10) "drained -1"
}
int(1)
bool(true)
