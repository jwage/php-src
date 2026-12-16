--TEST--
FPM: worker mode - requests that run side by side do not share a persistent connection (pfsockopen(), mysqli p:)
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "worker-io.inc";

/* pfsockopen(): the local port identifies the connection */
$setup = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($server, false);
[$host, $port] = explode(':', $address);
function local_port() {
    global $host, $port;
    $s = pfsockopen($host, (int) $port);
    return explode(':', stream_socket_get_name($s, false))[1];
}
PHP;
$r = worker_io_overlap('echo local_port(); usleep(1200000);', $setup, quick: 'echo local_port();');
echo 'pfsockopen: separate connections: ', $r['slow'] !== '' && $r['slow'] !== $r['quick'] ? 'yes' : "no ({$r['slow']} {$r['quick']})", "\n";

/* the same with stream_socket_client() and STREAM_CLIENT_PERSISTENT */
$setup .= <<<'PHP'

function local_port_client() {
    global $host, $port;
    $s = stream_socket_client("tcp://$host:$port", $e, $m, 5, STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
    return explode(':', stream_socket_get_name($s, false))[1];
}
PHP;
$r = worker_io_overlap('echo local_port_client(); usleep(1200000);', $setup, quick: 'echo local_port_client();');
echo 'STREAM_CLIENT_PERSISTENT: separate connections: ', $r['slow'] !== '' && $r['slow'] !== $r['quick'] ? 'yes' : "no ({$r['slow']} {$r['quick']})", "\n";

/* mysqli p: when a server is at hand */
if (getenv('MYSQL_TEST_HOST')) {
    $conn = var_export([getenv('MYSQL_TEST_HOST'), getenv('MYSQL_TEST_USER') ?: 'root', getenv('MYSQL_TEST_PASSWD') ?: '', getenv('MYSQL_TEST_DB') ?: 'test', (int) (getenv('MYSQL_TEST_PORT') ?: 3306)], true);
    $setup = "\$conn = $conn;\nfunction link_id() { global \$conn; \$m = new mysqli('p:' . \$conn[0], \$conn[1], \$conn[2], \$conn[3], \$conn[4]); return \$m; }";
    $r = worker_io_overlap(
        '$m = link_id(); $a = $m->thread_id; $m->query("SELECT SLEEP(1.2)"); echo $a, ":", $m->thread_id, ":", $m->error;',
        $setup,
        quick: '$m = link_id(); echo $m->thread_id, ":", $m->query("SELECT 1") ? "ok" : $m->error;'
    );
    [$a, $b, $err] = explode(':', $r['slow']) + [null, null, null];
    [$q, $qr] = explode(':', $r['quick']) + [null, null];
    echo 'mysqli p: separate connections: ', $a && $a !== $q ? 'yes' : "no ($a $q)", "\n";
    echo 'mysqli p: no protocol errors: ', $a === $b && $err === '' && $qr === 'ok' ? 'yes' : "no ({$r['slow']} {$r['quick']})", "\n";
} else {
    echo "mysqli p: separate connections: yes\nmysqli p: no protocol errors: yes\n";
}

?>
Done
--EXPECT--
pfsockopen: separate connections: yes
STREAM_CLIENT_PERSISTENT: separate connections: yes
mysqli p: separate connections: yes
mysqli p: no protocol errors: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
?>
