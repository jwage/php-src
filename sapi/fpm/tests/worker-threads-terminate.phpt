--TEST--
FPM: worker mode - request_terminate_timeout ends the child of a pool with threads when its oldest request is overdue
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts();
// ThreadSanitizer holds SIGTERM back from a thread that is running PHP code in a loop, so the child only dies by SIGKILL
if (getenv('TSAN_OPTIONS') !== false) die('skip the sanitizer delays SIGTERM');
?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-terminate.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'stuck') {
        // never ends by itself, and does not wait
        while (true) {
        }
    }
    echo 'ok ', $_GET['who'], ' ', getmypid();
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
request_terminate_timeout = 2
catch_workers_output = yes
php_admin_value[max_execution_time] = 0
worker.script = $script
worker.threads = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

preg_match('/ok first (\d+)/', $tester->request(query: 'who=first')->getBody(), $m);
$oldPid = $m[1];

$stuck = threads_send($tester->getAddr(), 'who=stuck');
// the other thread keeps serving while the first is stuck
$served = 0;
for ($n = 0; $n < 3; $n++) {
    $served += str_contains((string) $tester->request(query: 'who=other')->getBody(), 'ok other') ? 1 : 0;
}
echo "served meanwhile: $served\n";

// after the timeout the master ended the child, a new one answers
// the message names the request that is overdue, not one of the others that ran meanwhile
$tester->expectLogPattern('/request: "GET \/x\.php\?who=stuck[^"]*"\) execution timed out \(2\.\d+ sec\), terminating/', timeoutSeconds: 10);
echo 'stuck request answered: ', threads_body($stuck) === '' ? 'no' : 'yes', "\n";
$new = false;
for ($try = 0; $try < 50 && !$new; $try++) {
    $body = '';
    try {
        $body = $tester->request(query: 'who=last')->getBody();
    } catch (Throwable) {
    }
    $new = preg_match('/ok last (\d+)/', (string) $body, $m) && $m[1] !== $oldPid;
    $new || usleep(200000);
}
echo 'new child: ', $new ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
served meanwhile: 3
stuck request answered: no
new child: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-terminate.worker.src.php');
?>
