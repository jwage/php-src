--TEST--
FPM: worker mode - ext-parallel: max_execution_time inside a parallel runtime ends the task, and a request that blocks on a task is stopped only when the wait ends
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* Every thread has its own execution timer (ZEND_MAX_EXECUTION_TIMERS), also the
 * threads that ext-parallel starts: a task that loops past the limit gets the
 * fatal error in its own thread, the future is "killed", and neither the request
 * that waits for it by polling nor the other requests of the thread notice.
 * A request that waits in Future::value() is in a pthread condition wait: the
 * timer signal is delivered but the wait goes on, so the limit is enforced when
 * the task ends (the engine checks it then), not on time. */
$script = parallel_script('worker-parallel-execution-time', <<<'BODY'
    $runtime = new Runtime();
    $future = $runtime->run(function (string $mode) {
        if ($mode === 'loop') {
            ini_set('max_execution_time', '1');
            for (;;) {
            }
        }
        if ($mode === 'blocked') {
            usleep(2500000);
        }
        return 'finished';
    }, [$_GET['mode']]);
    if ($_GET['mode'] === 'blocked') {
        ini_set('max_execution_time', '1');
        // blocks the thread in the extension; the engine reports the limit when it returns
        echo json_encode(['value' => $future->value(), 'pid' => getmypid()]);
        return;
    }
    try {
        $value = parallel_wait($future);
    } catch (\Throwable $e) {
        $value = get_class($e) . ': ' . $e->getMessage();
    }
    echo json_encode(['value' => $value, 'pid' => getmypid()]);
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

$pid = json_decode($tester->request(query: 'mode=quick')->getBody(), true)['pid'];

// a looping task is ended after about a second, a request that comes in meanwhile is not held up
$started = hrtime(true);
$loop = threads_send($tester->getAddr(), 'mode=loop');
usleep(200000);
$quick = json_decode($tester->request(query: 'mode=quick')->getBody(), true);
$quickSeconds = (hrtime(true) - $started) / 1e9;
$loop = json_decode(threads_body($loop), true);
$loopSeconds = (hrtime(true) - $started) / 1e9;
echo 'loop: ', $loop['value'], "\n";
echo 'loop ended by the limit: ', $loopSeconds > 0.9 && $loopSeconds < 5 ? 'yes' : "no ($loopSeconds s)", "\n";
echo 'other request meanwhile: ', $quick['value'], ', before the limit: ', $quickSeconds < 0.9 ? 'yes' : "no ($quickSeconds s)", "\n";
echo 'same child: ', $loop['pid'] === $pid && $quick['pid'] === $pid ? 'yes' : 'no', "\n";

// the request that blocks in value(): the limit is 1 s, the task takes 2.5 s
$started = hrtime(true);
$answer = threads_body(threads_send($tester->getAddr(), 'mode=blocked'));
$seconds = (hrtime(true) - $started) / 1e9;
echo 'blocked wait stopped by the limit: ', str_contains($answer, 'Maximum execution time of 1 second exceeded') ? 'yes' : 'no', ', after ', $seconds >= 2.4 ? 'the task ended' : "$seconds s", "\n";

echo 'child alive: ', json_decode($tester->request(query: 'mode=quick')->getBody(), true)['value'], "\n";
$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
loop: parallel\Future\Error\Killed: cannot retrieve value
loop ended by the limit: yes
other request meanwhile: finished, before the limit: yes
same child: yes
blocked wait stopped by the limit: yes, after the task ended
child alive: finished
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-execution-time.worker.src.php');
?>
