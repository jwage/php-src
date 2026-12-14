--TEST--
gethostbyname(), gethostbynamel(), gethostbyaddr() and host names of stream sockets look up through an IO hooks provider
--EXTENSIONS--
zend_test
sockets
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks on Windows lookups");
?>
--FILE--
<?php

function calls(): array {
    $c = zend_test_io_provider_stats()['calls'];
    return ['getaddrinfo' => $c['getaddrinfo'], 'getnameinfo' => $c['getnameinfo']];
}

// Without a provider the lookups are the library's, and no operation exists
zend_test_io_provider_install();
zend_test_io_provider_uninstall();
var_dump(gethostbyname('localhost'), gethostbynamel('localhost')[0], calls());

zend_test_io_provider_install();

// A provider that does not resolve (the default answer): the library resolves
var_dump(gethostbyname('localhost'), gethostbynamel('localhost')[0], calls());
zend_test_io_provider_reset();

// An address needs no lookup and does not reach the provider
var_dump(gethostbyname('127.0.0.1'), calls());

// A provider that resolves
zend_test_io_provider_answer('getaddrinfo', 'fake');
var_dump(gethostbyname('provider.test'), gethostbynamel('provider.test'));
var_dump(calls());

// A failed lookup: the name back, false for the list
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_NONAME);
var_dump(gethostbyname('missing.test'), gethostbynamel('missing.test'));

// The address of a name
zend_test_io_provider_answer('getnameinfo', 'fake');
var_dump(gethostbyaddr('192.0.2.1'), gethostbyaddr('2001:db8::1'));
var_dump(calls()['getnameinfo']);
zend_test_io_provider_answer('getnameinfo', 'done', 0, EAI_NONAME);
var_dump(gethostbyaddr('192.0.2.1'));

// A name of a stream socket
zend_test_io_provider_reset();
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_AGAIN);
var_dump(@stream_socket_client('tcp://lookup.test:80', $errno, $errstr, 1));
var_dump(str_contains($errstr, 'getaddrinfo for lookup.test failed'));
var_dump(calls()['getaddrinfo']);

$server = stream_socket_server('tcp://127.0.0.1:0');
$port = parse_url(stream_socket_get_name($server, false), PHP_URL_PORT);
var_dump(calls()['getaddrinfo']);
zend_test_io_provider_reset();
$client = stream_socket_client("tcp://127.0.0.1:$port");
var_dump(is_resource($client), calls()['getaddrinfo']);
zend_test_io_provider_answer('getaddrinfo', 'unsupported');
$client = stream_socket_client("tcp://localhost:$port");
var_dump(is_resource($client), calls()['getaddrinfo']);

// A long name is not turned away before the lookup (the provider decides), and an address is
// not looked up twice to find out that it is no name
zend_test_io_provider_reset();
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_AGAIN);
$long = str_repeat('a', 1100) . '.test';
var_dump(@stream_socket_client("tcp://$long:80", $errno, $errstr, 1));
var_dump(calls()['getaddrinfo']);
zend_test_io_provider_uninstall();

// Without a provider the library is asked, with the name as it is
var_dump(@stream_socket_client("tcp://$long:80", $errno, $errstr, 1));
var_dump(str_contains($errstr, 'getaddrinfo for ' . $long . ' failed'));
?>
--EXPECT--
string(9) "127.0.0.1"
string(9) "127.0.0.1"
array(2) {
  ["getaddrinfo"]=>
  int(0)
  ["getnameinfo"]=>
  int(0)
}
string(9) "127.0.0.1"
string(9) "127.0.0.1"
array(2) {
  ["getaddrinfo"]=>
  int(2)
  ["getnameinfo"]=>
  int(0)
}
string(9) "127.0.0.1"
array(2) {
  ["getaddrinfo"]=>
  int(0)
  ["getnameinfo"]=>
  int(0)
}
string(11) "10.11.12.13"
array(1) {
  [0]=>
  string(11) "10.11.12.13"
}
array(2) {
  ["getaddrinfo"]=>
  int(2)
  ["getnameinfo"]=>
  int(0)
}
string(12) "missing.test"
bool(false)
string(16) "provider.example"
string(16) "provider.example"
int(2)
string(9) "192.0.2.1"
bool(false)
bool(true)
int(1)
int(1)
bool(true)
int(0)
bool(true)
int(1)
bool(false)
int(1)
bool(false)
bool(true)
