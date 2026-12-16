--TEST--
Request state: a fatal error in an output handler while a request ends does not leave the handler running
--EXTENSIONS--
zend_test
--FILE--
<?php

error_reporting(E_ALL & ~E_DEPRECATED);

$results = zend_test_request_context_probe(
    fn() => 1,
    fn() => 2,
    function () {
        /* the handler runs when the request ends, and a fatal error unwinds out of it */
        ob_start(function ($buffer) {
            trigger_error('handler failed', E_USER_ERROR);
            return $buffer;
        });
        echo 'buffered';
        return 3;
    },
);

var_dump($results);
var_dump(zend_test_request_context_probe_ends());
var_dump(ob_get_level());
?>
--EXPECT--
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(2)
  [2]=>
  int(3)
}
array(2) {
  [0]=>
  bool(true)
  [1]=>
  bool(false)
}
int(0)
