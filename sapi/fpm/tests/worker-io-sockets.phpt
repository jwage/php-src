--TEST--
FPM: worker mode - ext/sockets writes, recvmsg, select and IPv6 lookups let the other requests run
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('sockets')) die("skip Linux with sockets");
if (!worker_io_php()) die("skip no CLI binary for the peer processes");
if (!worker_io_shim(sys_get_temp_dir())) die("skip no C compiler for the slow resolver shim (not in a sanitizer build)");
?>
--FILE--
<?php

require_once "worker-io.inc";

putenv('LD_PRELOAD=' . worker_io_shim(__DIR__));
putenv('IOSHIM_MS=2000');

// a peer that listens on a unix socket, takes its time, then reads (or writes) like a slow server
$peer = <<<'PHP'
function peer_server(string $then) {
    $path = sys_get_temp_dir() . '/worker-io-sockets-' . getmypid() . '.sock';
    @unlink($path);
    $code = '$s = stream_socket_server("unix://' . $path . '"); $c = stream_socket_accept($s, 20); usleep(2000000);' . $then;
    $GLOBALS['peer_proc'] = worker_peer($code);
    for ($i = 0; $i < 100 && !file_exists($path); $i++) {
        usleep(50000);
    }
    $c = socket_create(AF_UNIX, SOCK_STREAM, 0);
    socket_connect($c, $path);
    return [$c, $path];
}
PHP;
$drain = ' while (!feof($c)) { fread($c, 65536); }';

$cases = [
    'socket_write' => ['[$c, $path] = peer_server(\'' . $drain . '\'); echo socket_write($c, str_repeat("x", 4000000)); socket_close($c); @unlink($path);'],
    'socket_send' => ['[$c, $path] = peer_server(\'' . $drain . '\'); echo socket_send($c, $b = str_repeat("x", 4000000), strlen($b), 0); socket_close($c); @unlink($path);'],
    'socket_sendmsg' => ['[$c, $path] = peer_server(\'' . $drain . '\'); echo socket_sendmsg($c, ["iov" => [str_repeat("x", 4000000)]], 0); socket_close($c); @unlink($path);'],
    'socket_recvmsg' => ['[$c, $path] = peer_server(\'fwrite($c, "hello");\'); $m = ["buffer_size" => 16, "controllen" => 16]; socket_recvmsg($c, $m); echo $m["iov"][0]; socket_close($c); @unlink($path);'],
    'socket_select' => ['[$c, $path] = peer_server(\'fwrite($c, "hello");\'); $r = [$c]; $w = $e = null; echo socket_select($r, $w, $e, 15); socket_close($c); @unlink($path);'],
    'IPv6 name' => ['$s = socket_create(AF_INET6, SOCK_STREAM, SOL_TCP); echo @socket_connect($s, "slowhost.test", 80) ? "connected" : "failed";'],
    'socket_addrinfo_lookup' => ['socket_addrinfo_lookup("slowhost.test"); echo "done";'],
];
$expect = [
    'socket_write' => '4000000', 'socket_send' => '4000000', 'socket_sendmsg' => '4000000',
    'socket_recvmsg' => 'hello', 'socket_select' => '1', 'IPv6 name' => 'failed', 'socket_addrinfo_lookup' => 'done',
];

foreach ($cases as $name => [$code]) {
    $r = worker_io_overlap($code, $peer);
    echo str_pad($name . ':', 26), $r['slow'] === $expect[$name] ? 'result ok' : "result '{$r['slow']}'", ', other request served meanwhile: ', worker_io_served_meanwhile($r, 0.5), "\n";
}
putenv('LD_PRELOAD');

?>
Done
--EXPECT--
socket_write:             result ok, other request served meanwhile: yes
socket_send:              result ok, other request served meanwhile: yes
socket_sendmsg:           result ok, other request served meanwhile: yes
socket_recvmsg:           result ok, other request served meanwhile: yes
socket_select:            result ok, other request served meanwhile: yes
IPv6 name:                result ok, other request served meanwhile: yes
socket_addrinfo_lookup:   result ok, other request served meanwhile: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-shim.c');
@unlink(__DIR__ . '/worker-io-shim.so');
?>
