--TEST--
ext/sockets - a failed host name lookup is reported with the resolver's error code, also when it ran on a helper thread
--EXTENSIONS--
sockets
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_wait_handler')) die('skip needs the IO wait handler of zend_test');
?>
--FILE--
<?php

/* The name never resolves (RFC 6761). The code is -10000 - h_errno: HOST_NOT_FOUND,
 * NO_DATA or TRY_AGAIN (no resolver in a sandbox), never -10000, which is "no
 * error". With an IO wait handler installed the lookup runs on a helper thread,
 * whose h_errno is not the one this thread reads. */
function lookup_error(string $host): int
{
    $s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
    @socket_connect($s, $host, 80);
    return socket_last_error($s);
}

/* the thread's own h_errno must not be what an earlier inline lookup left behind:
 * the helper thread comes first */
foreach (['helper thread', 'inline'] as $how) {
    zend_test_io_wait_handler($how === 'helper thread' ? 10 : null);
    $err = lookup_error('no-such-host.invalid');
    echo $how, ': ', $err < -10000 && $err >= -10004 ? 'resolver error code' : "wrong code $err", "\n";
}
?>
--EXPECT--
helper thread: resolver error code
inline: resolver error code
