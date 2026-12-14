--TEST--
PDO opens a persistent connection as a normal one where the request can suspend
--EXTENSIONS--
pdo_sqlite
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
$options = [PDO::ATTR_PERSISTENT => true];

echo "-- no provider\n";
$db = new PDO('sqlite::memory:', null, null, $options);
var_dump($db->getAttribute(PDO::ATTR_PERSISTENT));

echo "-- a provider that can yield\n";
var_dump(zend_test_ioa_provider_install());
$db1 = new PDO('sqlite::memory:', null, null, $options);
$db2 = new PDO('sqlite::memory:', null, null, $options);
var_dump($db1->getAttribute(PDO::ATTR_PERSISTENT));
// they do not share a connection
$db1->exec('CREATE TABLE t (a)');
var_dump($db2->exec('CREATE TABLE t (a)'));

echo "-- it cannot park the caller now\n";
zend_test_ioa_set_yield(false);
$db4 = new PDO('sqlite::memory:', null, null, $options);
var_dump($db4->getAttribute(PDO::ATTR_PERSISTENT));
zend_test_ioa_provider_uninstall();

echo "-- provider removed\n";
$db3 = new PDO('sqlite::memory:', null, null, $options);
var_dump($db3->getAttribute(PDO::ATTR_PERSISTENT));
?>
--EXPECT--
-- no provider
bool(true)
-- a provider that can yield
bool(true)
bool(false)
int(0)
-- it cannot park the caller now
bool(true)
-- provider removed
bool(true)
