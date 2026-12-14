--TEST--
FPM: worker mode - stream_copy_to_stream() and copy() between files and sockets let the other requests run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-io-copy.worker.src.php';
$big = __DIR__ . '/worker-io-copy.big';
file_put_contents($big, str_repeat('0123456789abcdef', 256 * 1024)); // 4 MiB
file_put_contents($script, <<<PHP
<?php
// shared by the requests of this child, as a framework's connection would be
\$in = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
\$out = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

while (php_worker_handle_request(function () use (\$in, \$out) {
    \$start = hrtime(true);
    \$fast = fn () => (hrtime(true) - \$start) / 1e9 < 3 ? 'fast' : 'slow';
    switch (\$_GET['who']) {
        case 'from-socket':
            // waits for the peer to write: the copy must not hold the child
            \$tmp = tempnam(sys_get_temp_dir(), 'wioc');
            \$dst = fopen(\$tmp, 'w');
            stream_set_timeout(\$in[1], 5);
            \$n = stream_copy_to_stream(\$in[1], \$dst, 5);
            fclose(\$dst);
            echo 'from-socket: ', \$n, ' ', file_get_contents(\$tmp), ' ', \$fast();
            unlink(\$tmp);
            break;
        case 'to-socket':
            // the peer does not read for a while: a 4 MiB file does not fit the socket buffer
            \$src = fopen('$big', 'r');
            \$n = stream_copy_to_stream(\$src, \$out[0]);
            echo 'to-socket: ', \$n, ' ', \$fast();
            break;
        case 'peer':
            usleep(400000);
            fwrite(\$in[0], 'hello');
            stream_set_timeout(\$out[1], 5);
            \$got = 0;
            while (\$got < 4 * 1024 * 1024 && (\$s = fread(\$out[1], 65536)) !== false && \$s !== '') {
                \$got += strlen(\$s);
            }
            echo 'peer: ', \$got;
            break;
        default:
            echo 'quick';
    }
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
request_terminate_timeout = 15
worker.script = $script
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest([['query' => 'who=from-socket'], ['query' => 'who=to-socket'], ['query' => 'who=quick'], ['query' => 'who=peer']], readTimeout: 20000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody())), "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
from-socket: 5 hello fast
to-socket: 4194304 fast
quick
peer: 4194304
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-copy.worker.src.php');
@unlink(__DIR__ . '/worker-io-copy.big');
