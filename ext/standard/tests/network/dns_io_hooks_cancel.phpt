--TEST--
A lookup that the IO hooks provider cancels fails at once with the exception pending
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks on Windows lookups");
?>
--FILE--
<?php

// The provider cancels its caller with an exception. The function returns at once, raises no
// warning of its own and does not call back into PHP (the error handler never runs).
set_error_handler(function ($no, $str) { echo "HANDLER: $str\n"; return true; });

function attempt(string $name, string $op, callable $call): void {
    zend_test_io_provider_reset();
    zend_test_io_provider_answer($op, 'throw');
    try {
        $call();
        echo "$name: no exception\n";
    } catch (Exception $e) {
        echo "$name: ", $e->getMessage(), "\n";
    }
    $calls = array_filter(zend_test_io_provider_stats()['calls']);
    echo "  ", implode(',', array_map(fn($k, $v) => "$k=$v", array_keys($calls), $calls)), "\n";
}

zend_test_io_provider_install();

attempt('gethostbyname', 'getaddrinfo', fn() => gethostbyname('cancel.test'));
attempt('gethostbynamel', 'getaddrinfo', fn() => gethostbynamel('cancel.test'));
attempt('gethostbyaddr', 'getnameinfo', fn() => gethostbyaddr('192.0.2.1'));
attempt('gethostbyaddr IPv6', 'getnameinfo', fn() => gethostbyaddr('2001:db8::1'));
attempt('stream_socket_client', 'getaddrinfo', fn() => stream_socket_client('tcp://cancel.test:80'));
attempt('fsockopen', 'getaddrinfo', fn() => fsockopen('cancel.test', 80));
attempt('stream_socket_server', 'getaddrinfo', fn() => stream_socket_server('tcp://cancel.test:0'));

// Nothing is left behind: the next lookup works
zend_test_io_provider_reset();
zend_test_io_provider_answer('getaddrinfo', 'fake');
var_dump(gethostbyname('cancel.test'));

zend_test_io_provider_uninstall();
?>
--EXPECT--
gethostbyname: zend_test IO provider cancelled the operation
  getaddrinfo=1
gethostbynamel: zend_test IO provider cancelled the operation
  getaddrinfo=1
gethostbyaddr: zend_test IO provider cancelled the operation
  getnameinfo=1
gethostbyaddr IPv6: zend_test IO provider cancelled the operation
  getnameinfo=1
stream_socket_client: zend_test IO provider cancelled the operation
  getaddrinfo=1
fsockopen: zend_test IO provider cancelled the operation
  getaddrinfo=1
stream_socket_server: zend_test IO provider cancelled the operation
  getaddrinfo=1
string(11) "10.11.12.13"
