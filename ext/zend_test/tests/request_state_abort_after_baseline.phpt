--TEST--
Request state: a worker script that ends in the middle of a request releases what its baseline recorded
--EXTENSIONS--
zend_test
session
--INI--
report_memleaks=1
--FILE--
<?php

/* A SAPI that restarts the worker script after a fatal error ends the request
 * with php_worker_request_abort() and then shuts the request down; the heap goes
 * away, and so must everything the baseline recorded for the next requests (a
 * copy of it left behind would point into the old heap). A debug build reports
 * what is left allocated when the script ends. */
error_reporting(E_ALL & ~E_DEPRECATED);

class Wrapper {}
class Filter extends php_user_filter {}

/* what a script sets up while it boots */
set_error_handler(function () { return true; });
set_exception_handler(function () {});
spl_autoload_register(function () {});
spl_autoload_extensions('.boot');
stream_wrapper_register('boot', 'Wrapper');
stream_filter_register('boot.filter', 'Filter');
assert_options(ASSERT_CALLBACK, function () {});
session_set_save_handler(fn() => true, fn() => true, fn() => '', fn() => true, fn() => true, fn() => 0);
putenv('REQUEST_STATE_BOOT=1');
setlocale(LC_CTYPE, 'C');
register_shutdown_function(function () { echo "shutdown function\n"; });

zend_test_request_abort_after_baseline();

echo "done\n";
?>
--EXPECT--
done
shutdown function
