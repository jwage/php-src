--TEST--
FPM: worker mode - with threads, a request that fails to end restarts the script of its thread only
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

/* A fatal error in a destructor that runs when the request's data is dropped leaves the state of
 * the script partly reset: the thread boots the script again instead of serving with it. The other
 * threads keep theirs. */
$script = __DIR__ . '/worker-threads-end-failure.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
class Holder
{
    public function __destruct()
    {
        trigger_error('destructor failed', E_USER_ERROR);
    }
}
$boot = bin2hex(random_bytes(4));
while (php_worker_handle_request(function () use ($boot) {
    usleep(300000);
    if (($_GET['what'] ?? '') === 'fail') {
        $_GET['holder'] = new Holder();
    }
    echo json_encode(['boot' => $boot]);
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
worker.threads = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$before = array_values(array_unique(array_column(threads_rounds($tester->getAddr(), 2, 3), 'boot')));
echo 'threads before: ', count($before), "\n";

threads_body(threads_send($tester->getAddr(), 'what=fail'));

$boots = [];
for ($try = 0; $try < 20 && count($boots) < 2; $try++) {
    $boots = array_values(array_unique(array_merge($boots, array_column(threads_burst($tester->getAddr(), ['a=1', 'a=2']), 'boot'))));
}
echo 'boots seen: ', count($boots), "\n";
echo 'one thread kept its script: ', count(array_intersect($boots, $before)) === 1 ? 'yes' : 'no', "\n";
echo 'one thread has a new one: ', count(array_diff($boots, $before)) === 1 ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
threads before: 2
boots seen: 2
one thread kept its script: yes
one thread has a new one: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-end-failure.worker.src.php');
?>
