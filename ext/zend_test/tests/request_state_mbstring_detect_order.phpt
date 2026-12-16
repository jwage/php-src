--TEST--
Request state: mb_detect_order() and what a request found out about its input do not outlive it
--EXTENSIONS--
zend_test
mbstring
--FILE--
<?php

$default = mb_detect_order();

/* the second request ends while the first is set aside: only the last one to end, the
 * first, leaves anything behind in the module */
var_dump(zend_test_request_context_probe(
    function () { mb_detect_order(['ISO-8859-1', 'UTF-8']); mb_detect_encoding("\xe9", null, true); return mb_detect_order(); },
    fn() => mb_detect_order(),
    fn() => mb_detect_order(),
));
var_dump(mb_detect_order() === $default);
var_dump(mb_detect_order());
var_dump(mb_detect_encoding('abc'));
?>
--EXPECT--
array(3) {
  [0]=>
  array(2) {
    [0]=>
    string(10) "ISO-8859-1"
    [1]=>
    string(5) "UTF-8"
  }
  [1]=>
  array(2) {
    [0]=>
    string(5) "ASCII"
    [1]=>
    string(5) "UTF-8"
  }
  [2]=>
  array(2) {
    [0]=>
    string(10) "ISO-8859-1"
    [1]=>
    string(5) "UTF-8"
  }
}
bool(true)
array(2) {
  [0]=>
  string(5) "ASCII"
  [1]=>
  string(5) "UTF-8"
}
string(5) "ASCII"
