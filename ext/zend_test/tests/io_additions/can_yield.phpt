--TEST--
php_io_can_yield(): true only for a provider registered through the additions that can park the caller now
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
echo "-- no provider\n";
var_dump(zend_test_ioa_can_yield(), zend_test_ioa_owner());

echo "-- a provider that is not the additions' (the PR's own API): installed, but nothing knows it can park\n";
var_dump(zend_test_io_provider_install());
var_dump(zend_test_io_provider_active(), zend_test_ioa_can_yield(), zend_test_ioa_owner());
var_dump(zend_test_ioa_provider_install());
var_dump(zend_test_io_provider_uninstall());

echo "-- the additions' provider\n";
var_dump(zend_test_ioa_provider_install());
var_dump(zend_test_ioa_can_yield(), zend_test_ioa_owner());
var_dump(zend_test_ioa_provider_install());
var_dump(zend_test_io_provider_install());

echo "-- the provider says it cannot park the caller now\n";
zend_test_ioa_set_yield(false);
var_dump(zend_test_io_provider_active(), zend_test_ioa_can_yield(), zend_test_ioa_owner());
zend_test_ioa_set_yield(true);
var_dump(zend_test_ioa_can_yield());

echo "-- gone\n";
var_dump(zend_test_ioa_provider_uninstall());
var_dump(zend_test_io_provider_active(), zend_test_ioa_can_yield(), zend_test_ioa_owner());

echo "-- a record left by the additions does not make a later plain provider yield\n";
var_dump(zend_test_io_provider_install());
var_dump(zend_test_ioa_can_yield());
var_dump(zend_test_io_provider_uninstall());

echo "-- the flag for a provider that survives the request is reserved and refused\n";
var_dump(zend_test_ioa_register_persistent());
var_dump(zend_test_io_provider_active());
?>
--EXPECT--
-- no provider
bool(false)
NULL
-- a provider that is not the additions' (the PR's own API): installed, but nothing knows it can park
bool(true)
bool(true)
bool(false)
NULL
bool(false)
bool(true)
-- the additions' provider
bool(true)
bool(true)
string(19) "zend_test_additions"
bool(false)
bool(false)
-- the provider says it cannot park the caller now
bool(true)
bool(false)
string(19) "zend_test_additions"
bool(true)
-- gone
bool(true)
bool(false)
bool(false)
NULL
-- a record left by the additions does not make a later plain provider yield
bool(true)
bool(false)
bool(true)
-- the flag for a provider that survives the request is reserved and refused
bool(false)
bool(false)
