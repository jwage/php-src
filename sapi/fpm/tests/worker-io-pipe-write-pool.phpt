--TEST--
FPM: worker mode - writes to pipes that nobody reads do not use up the helper threads
--SKIPIF--
<?php
include "skipif.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "worker-io.inc";

/* 4 requests each start a command that does not read its stdin for 3s and write more
 * than a pipe holds to it, then a request looks up a host name (a job for a helper
 * thread). A write that waits on a helper thread for the reader uses up the pool of 4
 * and the lookup waits for the commands to end; a write that waits for the pipe in the
 * scheduler leaves the threads alone. */
$script = __DIR__ . '/worker-io-pipe-write-pool.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $t = microtime(true);
    switch ($_GET['who']) {
        case 'write':
            $p = proc_open(['sleep', '3'], [0 => ['pipe', 'r']], $pipes);
            @fwrite($pipes[0], str_repeat('x', 1 << 20));
            fclose($pipes[0]);
            proc_close($p);
            break;
        case 'lookup':
            gethostbyname('localhost');
            break;
    }
    printf('%s %.2f', $_GET['who'], microtime(true) - $t);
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
worker.script = $script
worker.concurrency = 8
worker.max_helper_threads = 4
EOT;
$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();
$requests = [];
for ($i = 0; $i < 4; $i++) {
    $requests[] = ['query' => 'who=write'];
}
$requests[] = ['query' => 'who=lookup', 'delay' => 700000];
$requests[] = ['query' => 'who=none'];
$responses = $tester->multiRequest($requests, readTimeout: 30000);
$tester->terminate();
$tester->close();

$out = [];
foreach ($responses as $r) {
    [$who, $took] = explode(' ', trim($r->getBody()));
    $out[$who][] = (float) $took;
}
echo "the writes wait for the commands: ", min($out['write']) >= 2.0 ? 'yes' : 'no', "\n";
echo "the lookup is not held up: ", $out['lookup'][0] < 1.0 ? 'yes' : 'no (' . $out['lookup'][0] . 's)', "\n";
echo "a request that needs no thread is served at once: ", $out['none'][0] < 0.5 ? 'yes' : 'no', "\n";

?>
Done
--EXPECT--
the writes wait for the commands: yes
the lookup is not held up: yes
a request that needs no thread is served at once: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-pipe-write-pool.worker.src.php');
?>
