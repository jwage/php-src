--TEST--
sleep(), usleep(), time_nanosleep() and time_sleep_until() keep waiting when the IO wait handler returns early
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO wait hook on Windows");
?>
--FILE--
<?php

// The handler wakes up after 10ms, as a handler with other work to do may, and
// reports a timeout. The caller is responsible for waiting until its deadline.
zend_test_io_wait_handler(10);

function took(callable $f): float {
    $start = hrtime(true);
    $f();
    return (hrtime(true) - $start) / 1e6;
}

var_dump(took(fn () => usleep(200000)) >= 195);
var_dump(took(fn () => time_nanosleep(0, 200000000)) >= 195);
var_dump(took(fn () => time_sleep_until(microtime(true) + 0.2)) >= 195);
var_dump(took(function () { var_dump(sleep(1)); }) >= 995);

zend_test_io_wait_handler(null);
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
int(0)
bool(true)
