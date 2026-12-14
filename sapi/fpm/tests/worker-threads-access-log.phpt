--TEST--
FPM: worker mode - the access log of requests in different threads shows each request's own URI and duration
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-access-log.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $until = hrtime(true) + ($_GET['who'] === 'slow' ? 400_000_000 : 50_000_000);
    while (hrtime(true) < $until) {
    }
    echo 'ok';
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
access.log = {{FILE:LOG:ACC}}
access.format = "%r %q %{mili}d"
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.threads = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$clients = [];
$clients[] = threads_send($tester->getAddr(), 'who=slow', '/slow');
usleep(50000);
for ($n = 0; $n < 3; $n++) {
    $clients[] = threads_send($tester->getAddr(), "who=fast&n=$n", "/fast$n");
}
foreach ($clients as $client) {
    threads_body($client);
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();
ob_start();
$tester->printAccessLog();
$lines = explode("\n", trim(ob_get_clean()));
sort($lines);
foreach ($lines as $line) {
    [$uri, $query, $ms] = explode(' ', $line);
    echo $uri, ' ', $query, ' ', $ms >= 300 ? 'long' : 'short', "\n";
}
?>
Done
--EXPECT--
/fast0 who=fast&n=0 short
/fast1 who=fast&n=1 short
/fast2 who=fast&n=2 short
/slow who=slow long
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-access-log.worker.src.php');
?>
