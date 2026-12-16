--TEST--
Request state: the text domain is put back when a request ends, except under ZTS where it belongs to every thread
--EXTENSIONS--
zend_test
gettext
--FILE--
<?php

$boot = textdomain(null);

zend_test_request_context_probe(
    function () {
        textdomain('zend_test_rs14');
        return 1;
    },
    fn() => 2,
    fn() => 3,
);

$kept = textdomain(null) === 'zend_test_rs14';
textdomain($boot);

var_dump(ZEND_THREAD_SAFE === $kept);
?>
--EXPECT--
bool(true)
