--TEST--
Request state: a user stream wrapper a request left registered is released when the request ends
--EXTENSIONS--
zend_test
--FILE--
<?php

class Wrapper {}
stream_wrapper_register('boot', 'Wrapper');

$count = fn() => count(get_resources('stream factory'));
$before = $count();

/* the first request registers one and is set aside; the second registers its own and ends */
var_dump(zend_test_request_context_probe(
    function () { stream_wrapper_register('first', 'Wrapper'); return in_array('first', stream_get_wrappers(), true); },
    function () { stream_wrapper_register('second', 'Wrapper'); return in_array('first', stream_get_wrappers(), true); },
    fn() => in_array('first', stream_get_wrappers(), true),
));
/* the resources of both are gone, the script's own is not */
var_dump($count() - $before);
var_dump(in_array('boot', stream_get_wrappers(), true), in_array('first', stream_get_wrappers(), true));
?>
--EXPECT--
array(3) {
  [0]=>
  bool(true)
  [1]=>
  bool(false)
  [2]=>
  bool(true)
}
int(0)
bool(true)
bool(false)
