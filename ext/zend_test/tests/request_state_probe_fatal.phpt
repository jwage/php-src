--TEST--
Request context probe: a fatal error in a callback while a request is set aside leaves nothing behind
--EXTENSIONS--
zend_test
--INI--
report_memleaks=1
--FILE--
<?php

error_reporting(E_ALL & ~E_DEPRECATED);

$keep = [1, 2, 3];
register_shutdown_function(function () { echo "shutdown\n"; });

/* the first request's buffer is still open when the script dies: the shutdown function writes into it */
zend_test_request_context_probe(
    function () use ($keep) { ob_start(); echo 'held'; return $keep; },
    function () { trigger_error('boom', E_USER_ERROR); },
    fn() => 3,
);
echo "not reached\n";
?>
--EXPECTF--
Fatal error: boom in %s on line %d
heldshutdown