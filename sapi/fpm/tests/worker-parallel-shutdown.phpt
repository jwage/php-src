--TEST--
FPM: worker mode - ext-parallel: graceful reload, stop and pm.max_requests with a runtime that outlives the requests and tasks that are running
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* The worker script creates one runtime when it boots, per thread, and keeps it
 * for its whole life: tasks of different requests queue on it. When the child
 * stops, the script ends with the runtime alive and its thread running a task;
 * the runtime is closed then and the child waits for the task (the thread polls
 * the IO wait hook again and again meanwhile, which the scheduler no longer
 * serves). */
$script = parallel_script('worker-parallel-shutdown', <<<'BODY'
    global $runtime;
    $future = $runtime->run(function () {
        // a task that keeps calling the IO wait hook, in a thread without a scheduler
        $until = hrtime(true) + 300000000;
        while (hrtime(true) < $until) {
            usleep(1000);
        }
        return 'task';
    });
    echo 'finished ', $_GET['n'] ?? '?', ' ', parallel_wait($future), ' ', getmypid();
BODY, '$runtime = new Runtime();');

function answer($client): string
{
    return preg_match('/finished (\d+) task (\d+)/', threads_body($client), $m) ? "finished $m[1]" : 'nothing';
}

foreach ([['concurrency' => 4, 'threads' => 1], ['concurrency' => 2, 'threads' => 2]] as $config) {
    echo "== concurrency {$config['concurrency']}, threads {$config['threads']}\n";
    $tester = new FPM\Tester(parallel_config($script, ...$config, extra: "pm.max_requests = 7"));
    parallel_start($tester);

    // requests in flight, running tasks on the runtimes, while the pool is reloaded
    $clients = [];
    for ($n = 1; $n <= 4; $n++) {
        $clients[] = threads_send($tester->getAddr(), "n=$n");
    }
    usleep(150000);
    $tester->reload();
    echo 'reload: ', implode(', ', array_map('answer', $clients)), "\n";

    $clients = [];
    for ($n = 5; $n <= 8; $n++) {
        $clients[] = threads_send($tester->getAddr(), "n=$n");
    }
    usleep(150000);
    $tester->signal('QUIT');
    echo 'stop: ', implode(', ', array_map('answer', $clients)), "\n";
    $tester->close();

    // pm.max_requests: the children are replaced while tasks run
    $tester = new FPM\Tester(parallel_config($script, ...$config, extra: "pm.max_requests = 3"));
    parallel_start($tester);
    $clients = [];
    for ($n = 1; $n <= 10; $n++) {
        $clients[] = threads_send($tester->getAddr(), "n=$n");
    }
    $pids = [];
    $answered = 0;
    foreach ($clients as $client) {
        if (preg_match('/finished (\d+) task (\d+)/', threads_body($client), $m)) {
            $answered++;
            $pids[$m[2]] = true;
        }
    }
    echo "max_requests: answered $answered of 10, ", count($pids) >= 2 ? 'children were replaced' : 'one child', "\n";
    $tester->terminate();
    $tester->close();
}

?>
Done
--EXPECT--
== concurrency 4, threads 1
reload: finished 1, finished 2, finished 3, finished 4
stop: finished 5, finished 6, finished 7, finished 8
max_requests: answered 10 of 10, children were replaced
== concurrency 2, threads 2
reload: finished 1, finished 2, finished 3, finished 4
stop: finished 5, finished 6, finished 7, finished 8
max_requests: answered 10 of 10, children were replaced
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-shutdown.worker.src.php');
?>
