--TEST--
php_io_can_yield(): a provider cleared at the end of the request leaves nothing that answers for the next one
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
zend_test_ioa_provider_install();
register_shutdown_function(function () {
    // still installed while the shutdown functions run
    var_dump(zend_test_ioa_can_yield());
});
echo "end\n";
?>
--EXPECT--
end
bool(true)
