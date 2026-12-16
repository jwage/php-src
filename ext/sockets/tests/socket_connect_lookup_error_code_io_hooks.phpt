--TEST--
ext/sockets - a failed host name lookup is reported with the resolver's error code, also when an IO hooks provider did it
--EXTENSIONS--
sockets
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks on Windows lookups");
?>
--FILE--
<?php

/* The code is -10000 - h_errno: HOST_NOT_FOUND (1), TRY_AGAIN (2), NO_RECOVERY (3) or
 * NO_DATA (4), never -10000, which is "no error". The provider's failure is a getaddrinfo()
 * code, and h_errno is what the caller of gethostbyname() reads. */
function lookup_error(string $host): int
{
    $s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    @socket_connect($s, $host, 80);
    return socket_last_error($s);
}

zend_test_io_provider_install();

foreach (['EAI_NONAME' => -10001, 'EAI_AGAIN' => -10002, 'EAI_FAIL' => -10003] as $name => $expected) {
    zend_test_io_provider_answer('getaddrinfo', 'done', 0, constant($name));
    $err = lookup_error('no-such-host.invalid');
    echo $name, ': ', $err === $expected ? 'ok' : "wrong code $err", "\n";
}

/* an earlier failure is not what a later one reports */
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_NONAME);
lookup_error('no-such-host.invalid');
zend_test_io_provider_answer('getaddrinfo', 'done', 0, EAI_AGAIN);
echo lookup_error('no-such-host.invalid') === -10002 ? "ok\n" : "stale\n";

zend_test_io_provider_uninstall();

/* without a provider the library's call, as ever */
$err = lookup_error('no-such-host.invalid');
echo $err < -10000 && $err >= -10004 ? "resolver error code\n" : "wrong code $err\n";
?>
--EXPECT--
EAI_NONAME: ok
EAI_AGAIN: ok
EAI_FAIL: ok
ok
resolver error code
