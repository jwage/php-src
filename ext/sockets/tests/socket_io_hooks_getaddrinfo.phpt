--TEST--
socket_addrinfo_lookup() and host names of IPv6 sockets look up through an IO hooks provider
--EXTENSIONS--
sockets
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks on Windows sockets");
?>
--FILE--
<?php

function calls(): int {
    return zend_test_io_provider_stats()['calls']['getaddrinfo'];
}

// Without a provider the lookup is the library's
zend_test_io_provider_install();
zend_test_io_provider_uninstall();
var_dump(count(socket_addrinfo_lookup('localhost', null, ['ai_socktype' => SOCK_STREAM])) > 0);
var_dump(calls());

zend_test_io_provider_install();

// A provider that does not resolve (the default answer): the library resolves
var_dump(count(socket_addrinfo_lookup('localhost', null, ['ai_socktype' => SOCK_STREAM])) > 0);
var_dump(calls());

// A numeric host needs no lookup and does not reach the provider
var_dump(count(socket_addrinfo_lookup('127.0.0.1', null, ['ai_socktype' => SOCK_STREAM])));
var_dump(calls());

// A provider that resolves: its list is the answer, and is freed with its own function
zend_test_io_provider_answer('getaddrinfo', 'fake');
$list = socket_addrinfo_lookup('provider.test', null, ['ai_socktype' => SOCK_STREAM]);
var_dump(count($list), socket_addrinfo_explain($list[0])['ai_addr']['sin_addr']);
var_dump(calls());

// A name of an IPv6 socket is looked up too
$socket = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP);
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_NONAME);
var_dump(@socket_connect($socket, 'provider.test', 80));
var_dump(calls());

// A lookup that failed reports its code
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_NONAME);
var_dump(socket_addrinfo_lookup('provider.test', null, ['ai_socktype' => SOCK_STREAM]));
zend_test_io_provider_uninstall();
?>
--EXPECT--
bool(true)
int(0)
bool(true)
int(1)
int(1)
int(1)
int(1)
string(11) "10.11.12.13"
int(2)
bool(false)
int(3)
bool(false)
