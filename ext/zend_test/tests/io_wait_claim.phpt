--TEST--
IO wait hook: one owner at a time, a second one is refused and says who holds it
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip the IO wait hook is POSIX only");
?>
--FILE--
<?php
function show(string $what): void {
    echo $what, ': installed=', var_export(zend_test_io_wait_installed(), true),
        ' owner=', var_export(zend_test_io_wait_owner(), true), "\n";
}

show('start');

echo "-- a claims it\n";
var_dump(zend_test_io_wait_claim('runtime-a', 'a'));
show('after claim a');

echo "-- the same handler again is not a conflict\n";
var_dump(zend_test_io_wait_claim('runtime-a', 'a'));

echo "-- b is refused and changes nothing\n";
var_dump(zend_test_io_wait_claim('runtime-b', 'b'));
show('after claim b');

echo "-- an embedder that names nobody does not take it from a named owner\n";
var_dump(zend_test_io_wait_set('b'));
show('after set b');
var_dump(zend_test_io_wait_set('a'));

echo "-- b cannot release what it does not hold\n";
zend_test_io_wait_release('b');
show('after release b');

echo "-- the sleep still goes through the owner's handler and works\n";
$t = hrtime(true);
usleep(20000);
var_dump((hrtime(true) - $t) / 1e6 >= 19);

echo "-- a gives it back, b can have it\n";
zend_test_io_wait_release('a');
show('after release a');
var_dump(zend_test_io_wait_claim('runtime-b', 'b'));
show('after claim b');
zend_test_io_wait_release('b');
show('end');

echo "-- an unnamed install is replaced by an unnamed install, and cleared by NULL\n";
var_dump(zend_test_io_wait_set('a'));
show('set a');
var_dump(zend_test_io_wait_set('b'));
show('set b');
var_dump(zend_test_io_wait_claim('runtime-a', 'a'));
show('claim a over an unnamed b');
zend_test_io_wait_release('b');
?>
--EXPECTF--
start: installed=NULL owner=NULL
-- a claims it
bool(true)
after claim a: installed='a' owner='runtime-a'
-- the same handler again is not a conflict
bool(true)
-- b is refused and changes nothing
bool(false)
after claim b: installed='a' owner='runtime-a'
-- an embedder that names nobody does not take it from a named owner

Warning: The IO wait hook is owned by runtime-a: a handler installed with php_io_wait_set_handler() does not replace it in Unknown on line 0
bool(false)
after set b: installed='a' owner='runtime-a'
bool(true)
-- b cannot release what it does not hold
after release b: installed='a' owner='runtime-a'
-- the sleep still goes through the owner's handler and works
bool(true)
-- a gives it back, b can have it
after release a: installed=NULL owner=NULL
bool(true)
after claim b: installed='b' owner='runtime-b'
end: installed=NULL owner=NULL
-- an unnamed install is replaced by an unnamed install, and cleared by NULL
bool(true)
set a: installed='a' owner='an unnamed handler'
bool(true)
set b: installed='b' owner='an unnamed handler'
bool(false)
claim a over an unnamed b: installed='b' owner='an unnamed handler'
