--TEST--
IO hooks: a provider installs once, a second one is refused, uninstalling clears it
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
var_dump(zend_test_io_provider_active());
var_dump(zend_test_io_provider_uninstall());
var_dump(zend_test_io_provider_install());
var_dump(zend_test_io_provider_active());
// The core refuses a second provider while one is installed
var_dump(zend_test_io_provider_install());
var_dump(zend_test_io_provider_active());
var_dump(zend_test_io_provider_uninstall());
var_dump(zend_test_io_provider_active());
var_dump(zend_test_io_provider_uninstall());
// And a new one can be installed afterwards
var_dump(zend_test_io_provider_install());
var_dump(zend_test_io_provider_uninstall());
var_dump(zend_test_io_provider_stats()['dtor_calls']);
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(false)
bool(false)
bool(true)
bool(true)
int(2)
