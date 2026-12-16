--TEST--
Request state: a fatal error in a destructor that runs when the request data is dropped is reported to the SAPI
--EXTENSIONS--
zend_test
--FILE--
<?php

error_reporting(E_ALL & ~E_DEPRECATED);

class Holder
{
    public function __destruct()
    {
        trigger_error('destructor failed', E_USER_ERROR);
    }
}

$results = zend_test_request_context_probe(
    fn() => 1,
    fn() => 2,
    function () {
        $_GET['holder'] = new Holder();
        return 3;
    },
);
var_dump($results, zend_test_request_context_probe_ends());

/* a request that ends cleanly answers true, also after one that did not */
$results = zend_test_request_context_probe(fn() => 1, fn() => 2, fn() => 3);
var_dump(zend_test_request_context_probe_ends());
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
array(2) {
  [0]=>
  bool(true)
  [1]=>
  bool(true)
}
