--TEST--
Request state: assert_options(ASSERT_CALLBACK) set while the script booted is back after every request
--EXTENSIONS--
zend_test
--FILE--
<?php

error_reporting(E_ALL & ~E_DEPRECATED);

function boot_callback() {}

assert_options(ASSERT_CALLBACK, 'boot_callback');

/* assert_options() is shared by the requests that overlap, and put back when the last one ends */
var_dump(zend_test_request_context_probe(
    function () { assert_options(ASSERT_CALLBACK, 'strlen'); return assert_options(ASSERT_CALLBACK); },
    fn() => assert_options(ASSERT_CALLBACK),
    fn() => assert_options(ASSERT_CALLBACK),
));
var_dump(assert_options(ASSERT_CALLBACK));

/* and again: the callback is recorded for every request, not used up by the first */
var_dump(zend_test_request_context_probe(fn() => 1, fn() => 2, fn() => 3));
var_dump(assert_options(ASSERT_CALLBACK));
?>
--EXPECT--
array(3) {
  [0]=>
  string(6) "strlen"
  [1]=>
  string(6) "strlen"
  [2]=>
  string(6) "strlen"
}
string(13) "boot_callback"
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(2)
  [2]=>
  int(3)
}
string(13) "boot_callback"
