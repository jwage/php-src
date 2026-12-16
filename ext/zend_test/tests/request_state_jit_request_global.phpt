--TEST--
Request state: $_REQUEST is built for a request that starts while another is set aside
--EXTENSIONS--
zend_test
--INI--
auto_globals_jit=1
--FILE--
<?php

/* $_REQUEST is used here, so it is built when this file is compiled: the closures below
 * are not compiled again for a request, nothing but the import can build it for them */
$probe = function (string $when) {
    return $when . ': ' . (isset($_REQUEST) ? 'array(' . count($_REQUEST) . ')' : 'unset');
};

var_dump(zend_test_request_context_probe(
    fn() => $probe('first'),
    fn() => $probe('second, while the first is set aside'),
    fn() => $probe('first again'),
));
?>
--EXPECT--
array(3) {
  [0]=>
  string(15) "first: array(0)"
  [1]=>
  string(46) "second, while the first is set aside: array(0)"
  [2]=>
  string(21) "first again: array(0)"
}
