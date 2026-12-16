--TEST--
Scheduler: operations the provider cannot park run in the core, with the results they have without a provider
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php
$r = zend_test_scheduler_probe(function () {
    // name resolution and connect are not parked by the scheduler: the core does them
    var_dump(gethostbyname('localhost') !== 'localhost');
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = stream_socket_get_name($server, false);
    $client = stream_socket_client("tcp://$name", $errno, $errstr, 5);
    var_dump(is_resource($client));
    $peer = stream_socket_accept($server, 5);
    fwrite($client, "hello");
    var_dump(fread($peer, 5));
    // a file read and write
    $file = tempnam(sys_get_temp_dir(), 'sch');
    var_dump(file_put_contents($file, 'data'), file_get_contents($file));
    unlink($file);
    // a read that waits for the other side: a Poll operation, which does park
    stream_set_timeout($peer, 0, 200000);
    var_dump(fread($peer, 1), stream_get_meta_data($peer)['timed_out']);
}, 1);
var_dump($r['events']);
?>
--EXPECT--
bool(true)
bool(true)
string(5) "hello"
int(4)
string(4) "data"
bool(false)
bool(true)
array(2) {
  [0]=>
  string(8) "finish 0"
  [1]=>
  string(10) "drained -1"
}
