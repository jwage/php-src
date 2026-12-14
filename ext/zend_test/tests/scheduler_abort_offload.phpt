--TEST--
Scheduler: a request aborted while it waits for an offloaded call or a lock fails the call and gives the helper thread's job up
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
    switch (zend_test_scheduler_request()) {
    case 0:
        // a private copy of the argument: nothing waits for the helper thread, which abandons the job
        try {
            zend_test_offload_sleep_copy(1500);
        } finally {
            L("not reached: finally");
        }
        L("not reached: after");
        break;
    case 1:
        // the argument is on the caller's stack, so the helper thread is waited for
        zend_test_offload_sleep(300);
        zend_test_offload_sleep(2500);
        L("not reached: after");
        break;
    case 2:
        zend_test_offload_flock_blocked();
        L("not reached: after the lock");
        break;
    }
}, 3, 1);
var_dump($r['events'], $r['unsafe']);
// the helper thread of the second request is waited for, as it uses the stack of the request
var_dump($r['elapsed_ms'] < 20000);
usleep(1000000);
var_dump(zend_test_offload_abandoned());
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
int(1)
array(0) {
}
