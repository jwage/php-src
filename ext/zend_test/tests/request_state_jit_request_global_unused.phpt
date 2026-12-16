--TEST--
Request state: $_REQUEST is not built for requests of a script that never uses it
--EXTENSIONS--
zend_test
--INI--
auto_globals_jit=1
--FILE--
<?php

/* the name is only in a string: nothing compiles a use of it */
var_dump(zend_test_request_context_probe(
    fn() => array_key_exists('_REQUEST', $GLOBALS),
    fn() => array_key_exists('_REQUEST', $GLOBALS),
    fn() => array_key_exists('_REQUEST', $GLOBALS),
));
?>
--EXPECT--
array(3) {
  [0]=>
  bool(false)
  [1]=>
  bool(false)
  [2]=>
  bool(false)
}
