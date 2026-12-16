--TEST--
FPM: worker mode - timeouts end one request and leave the others alone
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-timeouts.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    switch ($_GET['who']) {
        case 'waits':
            sleep(30);
            break;
        case 'spins':
            while (true) {
            }
        case 'yields':
            usleep(100000);
            while (true) {
            }
        case 'peer':
            usleep(400000);
            break;
    }
    echo 'done ', $_GET['who'];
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
worker.concurrency = 3
request_terminate_timeout = 1
php_admin_value[max_execution_time] = 1
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$start = hrtime(true);
[$peer, $waits] = $tester->multiRequest([['query' => 'who=peer'], ['query' => 'who=waits']], readTimeout: 15000);
echo 'peer: ', $peer->getBody(), "\n";
echo 'request that waits too long: ', str_contains((string) $waits->getBody(), 'done') ? 'finished' : 'ended', "\n";
echo 'ended early: ', (hrtime(true) - $start) / 1e9 < 10 ? 'yes' : 'no', "\n";

$spins = $tester->request(query: 'who=spins');
echo 'request that spins: ', str_contains((string) $spins->getBody(), 'Maximum execution time') ? 'maximum execution time' : 'other', "\n";
$yields = $tester->request(query: 'who=yields');
echo 'request that waits, then spins: ', str_contains((string) $yields->getBody(), 'Maximum execution time') ? 'maximum execution time' : 'other', "\n";
echo $tester->request(query: 'who=after')->getBody(), "\n";

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
peer: done peer
request that waits too long: ended
ended early: yes
request that spins: maximum execution time
request that waits, then spins: maximum execution time
done after
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-timeouts.worker.src.php');
?>
