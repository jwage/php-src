--TEST--
Request state: an entry registered after a request context was made is refused
--EXTENSIONS--
zend_test
--FILE--
<?php

[$before, $after] = zend_test_request_register_late();
var_dump($before === $after);
var_dump(in_array('zend_test.late', array_column(zend_test_request_state_registry(), 'name'), true));
?>
--EXPECTF--
Warning: Request state "zend_test.late" is not registered: the registry was already used to create a request context in %s on line %d
bool(true)
bool(false)
