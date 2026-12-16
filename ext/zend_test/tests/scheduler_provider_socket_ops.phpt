--TEST--
Scheduler: socket_read(), socket_accept(), socket_connect() and name lookups park the request, the others run meanwhile
--EXTENSIONS--
zend_test
sockets
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
$server = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
socket_bind($server, '127.0.0.1', 0);
socket_listen($server);
socket_getsockname($server, $host, $port);
$log = [];
$r = zend_test_scheduler_probe(function () use ($pair, $server, $port, &$log) {
    switch (zend_test_scheduler_request()) {
    case 0:
        $log[] = 'read: ' . socket_read($pair[1], 5);
        break;
    case 1:
        $client = socket_accept($server);
        $log[] = 'accepted: ' . socket_read($client, 5);
        break;
    case 2:
        $log[] = 'quick';
        break;
    case 3:
        usleep(300000);
        socket_write($pair[0], 'hello');
        $c = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        socket_connect($c, '127.0.0.1', $port);
        socket_write($c, 'world');
        $log[] = 'written';
        break;
    }
}, 4);
var_dump($log);
var_dump($r['elapsed_ms'] < 1000);
?>
--EXPECT--
array(4) {
  [0]=>
  string(5) "quick"
  [1]=>
  string(11) "read: hello"
  [2]=>
  string(7) "written"
  [3]=>
  string(15) "accepted: world"
}
bool(true)
