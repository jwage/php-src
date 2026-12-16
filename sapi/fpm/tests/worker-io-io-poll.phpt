--TEST--
FPM: worker mode - Io\Poll\Context::wait() lets the other requests run
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
if (!class_exists(Io\Poll\Context::class)) die("skip no Io\\Poll");
if (!worker_io_php()) die("skip no CLI binary for the peer processes");
?>
--FILE--
<?php

require_once "worker-io.inc";

$peer = <<<'PHP'
function peer_stream() {
    $path = sys_get_temp_dir() . '/worker-io-poll-' . getmypid() . '.sock';
    @unlink($path);
    worker_peer('$s = stream_socket_server("unix://' . $path . '"); $c = stream_socket_accept($s, 20); usleep(2000000); fwrite($c, "hello"); usleep(300000);');
    for ($i = 0; $i < 100 && !file_exists($path); $i++) {
        usleep(50000);
    }
    return [stream_socket_client("unix://$path"), $path];
}
PHP;

foreach (['Epoll', 'Poll'] as $backend) {
    $r = worker_io_overlap(
        '[$c, $path] = peer_stream();
         $ctx = new Io\Poll\Context(Io\Poll\Backend::' . $backend . ');
         $ctx->add(new StreamPollHandle($c), [Io\Poll\Event::Read], "data");
         $w = $ctx->wait(Time\Duration::fromSeconds(15));
         echo count($w), ":", $w ? $w[0]->getData() : "", ":", fread($c, 10);
         @unlink($path);',
        $peer
    );
    echo "$backend, an event: ", $r['slow'], ', other request served meanwhile: ', worker_io_served_meanwhile($r), "\n";

    // nothing arrives: the wait ends with its timeout
    $r = worker_io_overlap(
        '$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         $ctx = new Io\Poll\Context(Io\Poll\Backend::' . $backend . ');
         $ctx->add(new StreamPollHandle($pair[0]), [Io\Poll\Event::Read], "x");
         $t = microtime(true);
         echo count($ctx->wait(Time\Duration::fromMilliseconds(1500))), ":", microtime(true) - $t >= 1.4 ? "waited" : "early";'
    );
    echo "$backend, a timeout: ", $r['slow'], ', other request served meanwhile: ', worker_io_served_meanwhile($r), "\n";
}

?>
Done
--EXPECT--
Epoll, an event: 1:data:hello, other request served meanwhile: yes
Epoll, a timeout: 0:waited, other request served meanwhile: yes
Poll, an event: 1:data:hello, other request served meanwhile: yes
Poll, a timeout: 0:waited, other request served meanwhile: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
?>
