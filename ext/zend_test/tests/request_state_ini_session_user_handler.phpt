--TEST--
Request state: putting ini values back while a request is set aside accepts session.save_handler=user and runs no user error handler
--EXTENSIONS--
zend_test
session
--INI--
session.save_handler=files
--FILE--
<?php

/* nothing may be written before the probe: a response with headers sent changes what ini accepts */
error_reporting(E_ALL & ~E_DEPRECATED);

/* the script selects the user handler while it boots */
session_set_save_handler(
    fn() => true,
    fn() => true,
    fn() => '',
    fn() => true,
    fn() => true,
    fn() => 0,
);
$boot = ini_get('session.save_handler');

$errors = [];
set_error_handler(function ($no, $message) use (&$errors) { $errors[] = $message; return true; });

/* the first request goes back to files, then waits: putting "user" back for the
 * request that runs meanwhile is not an error of ini_set() */
$results = zend_test_request_context_probe(
    function () { return ini_set('session.save_handler', 'files'); },
    fn() => ini_get('session.save_handler'),
    fn() => ini_get('session.save_handler'),
);
var_dump($boot, $results, ini_get('session.save_handler'), $errors);
?>
--EXPECT--
string(4) "user"
array(3) {
  [0]=>
  string(4) "user"
  [1]=>
  string(4) "user"
  [2]=>
  string(5) "files"
}
string(4) "user"
array(0) {
}
