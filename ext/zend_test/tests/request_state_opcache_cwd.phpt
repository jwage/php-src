--TEST--
Request state: the baseline releases the working directory string opcache made for a relative include
--EXTENSIONS--
opcache
zend_test
--INI--
opcache.enable=1
opcache.enable_cli=1
report_memleaks=1
--FILE--
<?php

/* Resolving a relative path makes opcache keep the current directory as a string
 * of the request. The baseline starts the next request from nothing, and a
 * debug build reports the string if it is just forgotten. */
chdir(__DIR__);
var_dump(include './request_state_opcache_cwd.inc');

var_dump(zend_test_request_context_probe(fn() => 1, fn() => 2, fn() => 3));
?>
--EXPECT--
int(1)
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(2)
  [2]=>
  int(3)
}
