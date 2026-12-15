--TEST--
pfsockopen() and STREAM_CLIENT_PERSISTENT open a normal stream where the request can suspend, and share one otherwise
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--FILE--
<?php
/* How many connections a server of its own saw for two "persistent" opens. Each case has its own
 * server (so its own host and port, which a persistent stream is keyed by): a stream that an earlier
 * case left behind is not reused, whatever time the kernel takes to tell that its peer closed it. */
function connections(callable $open): int {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $addr = stream_socket_get_name($server, false);
    [$host, $port] = explode(':', $addr);
    $a = $open($host, (int) $port, $addr);
    $b = $open($host, (int) $port, $addr);
    $n = 0;
    while (($c = @stream_socket_accept($server, 0.2)) !== false) {
        $n++;
    }
    return $n;
}

$pfsockopen = fn($host, $port) => pfsockopen($host, $port);
$client = fn($host, $port, $addr) => stream_socket_client("tcp://$addr", $e, $s, 5, STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);

echo "-- no provider: shared\n";
var_dump(connections($pfsockopen));
var_dump(connections($client));

echo "-- a provider that can yield: not shared\n";
var_dump(zend_test_ioa_provider_install());
var_dump(zend_test_ioa_can_yield());
var_dump(connections($pfsockopen));
var_dump(connections($client));

echo "-- it cannot park the caller now: shared again\n";
zend_test_ioa_set_yield(false);
var_dump(connections($pfsockopen));
zend_test_ioa_set_yield(true);
zend_test_ioa_provider_uninstall();

echo "-- a provider the additions do not know: shared (not known to be able to park)\n";
var_dump(zend_test_io_provider_install());
var_dump(connections($pfsockopen));
zend_test_io_provider_uninstall();
?>
--EXPECT--
-- no provider: shared
int(1)
int(1)
-- a provider that can yield: not shared
bool(true)
bool(true)
int(2)
int(2)
-- it cannot park the caller now: shared again
int(1)
-- a provider the additions do not know: shared (not known to be able to park)
bool(true)
int(1)
