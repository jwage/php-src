--TEST--
mysqli_poll() waits through an Any of Poll members and a Timer with a provider, and is unchanged without one
--EXTENSIONS--
mysqli
zend_test
--SKIPIF--
<?php
require_once 'skipifconnectfailure.inc';
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (PHP_OS_FAMILY === 'Windows') die('skip no provider select on Windows');
?>
--FILE--
<?php
require_once 'connect.inc';

function poll_reaped(mysqli $link): array {
    // a query in flight on the connection, then a wait for its answer
    $link->query('SELECT SLEEP(0.2)', MYSQLI_ASYNC);
    $read = $error = $reject = [$link];
    $start = hrtime(true);
    $ready = mysqli_poll($read, $error, $reject, 5);
    $ms = (hrtime(true) - $start) / 1e6;
    $result = $read ? $link->reap_async_query() : false;
    if ($result) {
        $result->free();
    }
    return [$ready, count($read), $ms >= 150 && $ms < 4000];
}

function any_ops(): int { return zend_test_io_provider_active() ? zend_test_io_provider_stats()['calls']['any'] : 0; }

$link = my_mysqli_connect($host, $user, $passwd, $db, $port, $socket);

echo "No provider\n";
var_dump(poll_reaped($link), any_ops());

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
var_dump(poll_reaped($link));
var_dump(any_ops() >= 1);

echo "A cancelled wait\n";
zend_test_io_provider_answer('any', 'throw');
$link->query('SELECT SLEEP(0.2)', MYSQLI_ASYNC);
$read = $error = $reject = [$link];
try {
    mysqli_poll($read, $error, $reject, 5);
} catch (Exception $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
zend_test_io_provider_uninstall();
?>
--EXPECT--
No provider
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(1)
  [2]=>
  bool(true)
}
int(0)
A provider that leaves the wait to the core
array(3) {
  [0]=>
  int(1)
  [1]=>
  int(1)
  [2]=>
  bool(true)
}
bool(true)
A cancelled wait
Exception: zend_test IO provider cancelled the operation
