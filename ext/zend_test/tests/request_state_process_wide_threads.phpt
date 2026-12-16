--TEST--
Request state: what belongs to the whole process (umask, environment) is put back by a request that ends, except under ZTS
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die('skip umask() keeps no group or other bits on Windows');
?>
--FILE--
<?php

$boot_umask = umask();
$other = $boot_umask === 0027 ? 0022 : 0027;

zend_test_request_context_probe(
    function () use ($other) {
        umask($other);
        putenv('ZEND_TEST_RS14=request');
        return 1;
    },
    fn() => 2,
    fn() => 3,
);

$umask_kept = umask() === $other;
$env_kept = getenv('ZEND_TEST_RS14') === 'request';
umask($boot_umask);

/* NTS: nothing outlives the request. ZTS: other threads run requests on the same
 * process, so a reset that ends one request must not change it under them */
var_dump(ZEND_THREAD_SAFE === $umask_kept, ZEND_THREAD_SAFE === $env_kept);
?>
--EXPECT--
bool(true)
bool(true)
