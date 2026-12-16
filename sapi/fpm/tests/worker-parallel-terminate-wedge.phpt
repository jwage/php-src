--TEST--
FPM: worker mode - ext-parallel: a request that timed out and left a task that never ends does not leave the child hung
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* worker.concurrency above 1: the master does not enforce request_terminate_timeout, the child
 * ends the overdue request itself and restarts the script. The script's end destroys the Runtime,
 * and its destructor joins the thread, which runs a task that never ends (max_execution_time is 0, which
 * the pool's setting gives the thread too; with the default 30 s the task would be ended by the engine). */
$script = parallel_script('worker-parallel-terminate-wedge', <<<'BODY'
    if ($_GET['mode'] === 'quick') {
        echo json_encode(['pid' => getmypid()]);
        return;
    }
    $runtime = new Runtime();
    $future = $runtime->run(function () {
        for (;;) {
            usleep(1000);
        }
    });
    parallel_wait($future);
BODY);

$tester = new FPM\Tester(parallel_config($script, 3, 1, "request_terminate_timeout = 2\nphp_admin_value[max_execution_time] = 0"));
parallel_start($tester);
$pid = json_decode($tester->request(query: 'mode=quick')->getBody(), true)['pid'];
echo 'request answered: ', threads_body(threads_send($tester->getAddr(), 'mode=endless')) === '' ? 'no' : 'yes', "\n";

// the child is ended by itself after about as long again as the limit, and replaced
$after = null;
for ($try = 0; $try < 40 && $after === null; $try++) {
    $client = threads_send($tester->getAddr(), 'mode=quick');
    stream_set_timeout($client, 1);
    $after = json_decode(threads_body($client), true)['pid'] ?? null;
}
echo 'child answers again: ', $after ? 'yes' : 'no', ', ', $after !== null && $after !== $pid ? "new child\n" : "not a new child\n";
$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
request answered: no
child answers again: yes, new child
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-terminate-wedge.worker.src.php');
?>
