--TEST--
Request state: a fatal error in a reset hook is reported to the SAPI, the rest of the end still runs
--EXTENSIONS--
zend_test
--FILE--
<?php

error_reporting(E_ALL & ~E_DEPRECATED);

class Holder
{
    public static bool $fail = true;

    public function __destruct()
    {
        if (self::$fail) {
            trigger_error('destructor failed', E_USER_ERROR);
        }
    }
}

$precision = ini_get('precision');

$results = zend_test_request_context_probe(
    fn() => 1,
    fn() => 2,
    function () {
        /* the request's error handler holds the object: the handlers entry drops the handler
         * when the request ends, and the destructor runs inside that reset hook */
        ini_set('precision', '5');
        $holder = new Holder();
        set_error_handler(function () use ($holder) {});
        return 3;
    },
);
Holder::$fail = false;

var_dump($results);
/* the request that ended while the first was set aside had nothing to fail, the last one is the
 * one the SAPI would restart the script for */
var_dump(zend_test_request_context_probe_ends());
/* the cleanup that follows the end still ran */
var_dump($precision === ini_get('precision'));
?>
--EXPECTF--
Fatal error: destructor failed in %s on line %d
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(2)
  [2]=>
  int(3)
}
array(2) {
  [0]=>
  bool(true)
  [1]=>
  bool(false)
}
bool(true)
