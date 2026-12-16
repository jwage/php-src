--TEST--
IO hooks: the provider is cleared at request shutdown
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php
zend_test_io_provider_announce_shutdown();
var_dump(zend_test_io_provider_install());
register_shutdown_function(function () {
    // Shutdown functions run before the request is torn down: still installed
    var_dump(zend_test_io_provider_active());
    echo "shutdown function\n";
});
echo "end of script\n";
?>
--EXPECT--
bool(true)
end of script
bool(true)
shutdown function
zend_test IO provider: dtor called
