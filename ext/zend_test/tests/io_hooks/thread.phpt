--TEST--
IO hooks: the provider belongs to one thread
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (!PHP_ZTS) die('skip ZTS only');
?>
--FILE--
<?php
var_dump(zend_test_io_provider_install());
var_dump(zend_test_io_provider_active());
$r = zend_test_io_provider_in_other_thread();
var_dump($r['zts'], $r['active'], $r['provider_state']);
var_dump(zend_test_io_provider_uninstall());
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
bool(true)
