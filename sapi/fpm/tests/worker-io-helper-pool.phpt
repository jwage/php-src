--TEST--
FPM: worker mode - exec() and friends do not use up the helper threads, popen()/pclose() queue behind them without blocking the child
--SKIPIF--
<?php
include "skipif.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "worker-io.inc";

/* 4 requests each run a command that closes its output at once and lives for 2s,
 * then a request looks up a host name (a job for a helper thread) and one that
 * needs no thread at all. */
function run(string $how): array
{
    $script = __DIR__ . '/worker-io-helper-pool.worker.src.php';
    file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $t = microtime(true);
    switch ($_GET['who']) {
        case 'exec':
            exec('echo out; exec 1>&-; sleep 2');
            break;
        case 'shell_exec':
            shell_exec('echo out; exec 1>&-; sleep 2');
            break;
        case 'popen':
            $h = popen('echo out; exec 1>&-; sleep 2', 'r');
            fgets($h);
            pclose($h);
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
        $requests[] = ['query' => "who=$how"];
    }
    $requests[] = ['query' => 'who=lookup', 'delay' => 700000];
    $requests[] = ['query' => 'who=none'];
    $responses = $tester->multiRequest($requests, readTimeout: 30000);
    $tester->terminate();
    $tester->close();
    @unlink($script);

    $out = [];
    foreach ($responses as $r) {
        [$who, $took] = explode(' ', trim($r->getBody()));
        $out[$who][] = (float) $took;
    }

    return $out;
}

foreach (['exec', 'shell_exec'] as $how) {
    $out = run($how);
    echo "$how: the commands take their time: ", min($out[$how]) >= 1.5 ? 'yes' : 'no', "\n";
    echo "$how: the lookup is not held up: ", $out['lookup'][0] < 1.0 ? 'yes' : 'no (' . $out['lookup'][0] . 's)', "\n";
    echo "$how: a request that needs no thread is served at once: ", $out['none'][0] < 0.5 ? 'yes' : 'no', "\n";
}

/* popen()/pclose() cannot be polled: pclose() holds a helper thread while the process lives.
 * With all 4 threads in use the lookup waits for one (it does not get lost), the child is not blocked. */
$out = run('popen');
echo "popen: the commands take their time: ", min($out['popen']) >= 1.5 ? 'yes' : 'no', "\n";
echo "popen: the lookup waits for a thread and completes: ", $out['lookup'][0] > 0.8 && $out['lookup'][0] < 5 ? 'yes' : 'no (' . $out['lookup'][0] . 's)', "\n";
echo "popen: a request that needs no thread is served at once: ", $out['none'][0] < 0.5 ? 'yes' : 'no', "\n";

?>
Done
--EXPECT--
exec: the commands take their time: yes
exec: the lookup is not held up: yes
exec: a request that needs no thread is served at once: yes
shell_exec: the commands take their time: yes
shell_exec: the lookup is not held up: yes
shell_exec: a request that needs no thread is served at once: yes
popen: the commands take their time: yes
popen: the lookup waits for a thread and completes: yes
popen: a request that needs no thread is served at once: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-helper-pool.worker.src.php');
?>
