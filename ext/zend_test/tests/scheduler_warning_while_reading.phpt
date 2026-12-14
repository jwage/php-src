--TEST--
Scheduler: a warning raised while a request is read names the frame the fiber starts in
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
// the warning of a body over post_max_size is raised before the request's own function runs;
// without a name for the frame it used to crash the process
$r = zend_test_scheduler_probe(function () {
    echo "handler\n";
}, 1, 0, false, 1);
var_dump($r['events'], $r['bailed_out']);
?>
--EXPECT--
Warning: {scheduler}(): raised while the request is read in Unknown on line 0
handler
array(2) {
  [0]=>
  string(8) "finish 0"
  [1]=>
  string(10) "drained -1"
}
bool(false)
