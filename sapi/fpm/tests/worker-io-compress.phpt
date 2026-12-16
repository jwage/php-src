--TEST--
FPM: worker mode - compress.zlib:// and compress.bzip2:// over a slow http peer, bzopen() of a pipe, let the other requests run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('zlib') || !extension_loaded('bz2') || !function_exists('posix_mkfifo')) die("skip Linux with zlib, bz2 and posix"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-io-compress.worker.src.php';
$fifo = __DIR__ . '/worker-io-compress.fifo';
@unlink($fifo);
posix_mkfifo($fifo, 0600);
file_put_contents($script, <<<PHP
<?php
\$fifo = '$fifo';
// shared by the requests of this child
\$server = stream_socket_server('tcp://127.0.0.1:0');
\$port = (int) substr(strrchr(stream_socket_get_name(\$server, false), ':'), 1);

while (php_worker_handle_request(function () use (\$server, \$port, \$fifo) {
    \$start = hrtime(true);
    \$fast = fn () => (hrtime(true) - \$start) / 1e9 < 3 ? 'fast' : 'slow';
    switch (\$_GET['who']) {
        case 'zlib':
            echo 'zlib: ', implode('', gzfile("compress.zlib://http://127.0.0.1:\$port/gz")), ' ', \$fast();
            break;
        case 'bz2':
            \$f = bzopen("compress.bzip2://http://127.0.0.1:\$port/bz2", 'r');
            echo 'bz2: ', bzread(\$f, 100), ' ', \$fast();
            break;
        case 'bzopen':
            // a pipe handed to bzopen(): cat waits for the data to be written to the FIFO
            \$f = bzopen(popen("cat \$fifo", 'r'), 'r');
            echo 'bzopen: ', bzread(\$f, 100), ' ', \$fast();
            break;
        case 'server':
            // answers two requests: the headers at once, the body after a while
            for (\$i = 0; \$i < 2; \$i++) {
                \$c = stream_socket_accept(\$server, 10);
                \$line = fgets(\$c);
                while ((\$l = fgets(\$c)) !== false && trim(\$l) !== '') {
                }
                fwrite(\$c, "HTTP/1.0 200 OK\r\n\r\n");
                usleep(300000);
                fwrite(\$c, str_contains(\$line, '/gz') ? gzencode('hello gzip') : bzcompress('hello bzip2'));
                fclose(\$c);
            }
            // the bytes of the bzopen() reader
            file_put_contents(\$fifo, bzcompress('hello pipe'));
            echo 'served';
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
request_terminate_timeout = 20
worker.script = $script
worker.concurrency = 8
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$responses = $tester->multiRequest([
    ['query' => 'who=zlib'], ['query' => 'who=bz2'], ['query' => 'who=bzopen'],
    ['query' => 'who=quick'], ['query' => 'who=server'],
], readTimeout: 30000);
foreach ($responses as $r) {
    echo trim(preg_replace('/[^[:print:]]/', '', $r->getBody() ?? '')), "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
zlib: hello gzip fast
bz2: hello bzip2 fast
bzopen: hello pipe fast
quick
served
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-compress.worker.src.php');
@unlink(__DIR__ . '/worker-io-compress.fifo');
