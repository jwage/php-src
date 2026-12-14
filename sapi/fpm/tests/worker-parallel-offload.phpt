--TEST--
FPM: worker mode - ext-parallel: a parallel thread blocks on its own, it does not use the helper pool or the request thread's scheduler
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); if (PHP_OS_FAMILY !== 'Linux') die('skip Linux'); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* php_io_can_yield() answers per thread: true for the threads that run
 * requests through a scheduler, false for a thread of ext-parallel. Where it is
 * true, name lookups and pclose() run on a helper thread of the pool while the
 * caller is suspended; a parallel thread has nobody to suspend and must run
 * them itself. The helper threads of the child are counted. */
$script = parallel_script('worker-parallel-offload', <<<'BODY'
    $threads = fn () => count(glob('/proc/self/task/*'));
    $blocking = function () {
        // each of these goes through php_offload_run() in a thread that can yield
        gethostbynamel('localhost');
        $pipe = popen('echo x', 'r');
        stream_get_contents($pipe);
        pclose($pipe);
        $process = proc_open(['cat'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], str_repeat('x', 1000));
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        proc_close($process);
        return 1;
    };

    $runtime = new Runtime();
    parallel_wait($runtime->run(function () { usleep(1000); }));
    $before = $threads();
    parallel_wait($runtime->run($blocking));
    $inParallel = $threads() - $before;

    // the same calls in the request: they use the pool
    $before = $threads();
    $blocking();
    $inRequest = $threads() - $before;

    echo json_encode(['parallel' => $inParallel, 'request' => $inRequest]);
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 2, threads: 1));
parallel_start($tester);

$answer = json_decode($tester->request()->getBody(), true);
echo 'helper threads started by the parallel thread: ', $answer['parallel'], "\n";
echo 'helper threads started by the request: ', $answer['request'] > 0 ? 'some' : 'none', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
helper threads started by the parallel thread: 0
helper threads started by the request: some
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-offload.worker.src.php');
?>
