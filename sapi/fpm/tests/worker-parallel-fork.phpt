--TEST--
FPM: worker mode - ext-parallel: fork and exec while parallel threads and helper threads exist (proc_open, exec, popen in the request and in the thread)
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* The child is multi threaded: the request thread, ext-parallel's threads and the
 * helper threads of the offload pool (started by the name lookups below). Every
 * exec forks it; the forked child must not use the pool's notification pipes or
 * locks, and the parent must not lose a pipe or a byte to it. */
$script = parallel_script('worker-parallel-fork', <<<'BODY'
    $id = $_GET['id'];
    $runtime = new Runtime();
    $future = $runtime->run(function (string $id) {
        $out = [];
        for ($i = 0; $i < 20; $i++) {
            $line = [];
            exec("echo t$id-$i", $line);
            $out[] = $line[0];
            $pipe = popen("echo p$id-$i", 'r');
            $out[] = trim(stream_get_contents($pipe));
            pclose($pipe);
        }
        return $out;
    }, [$id]);

    $mine = [];
    for ($i = 0; $i < 20; $i++) {
        // a helper thread of the pool does the lookup while the request is suspended
        gethostbynamel('localhost');
        $mine[] = trim(shell_exec("echo r$id-$i"));
        $process = proc_open(['sh', '-c', "echo c$id-$i"], [1 => ['pipe', 'w']], $pipes);
        $mine[] = trim(stream_get_contents($pipes[1]));
        proc_close($process);
        usleep(1000);
    }
    $theirs = parallel_wait($future);

    $expected = [];
    $expectedMine = [];
    for ($i = 0; $i < 20; $i++) {
        array_push($expected, "t$id-$i", "p$id-$i");
        array_push($expectedMine, "r$id-$i", "c$id-$i");
    }
    echo json_encode(['id' => $id, 'thread' => $theirs === $expected, 'request' => $mine === $expectedMine]);
BODY);

foreach ([['concurrency' => 4, 'threads' => 1], ['concurrency' => 2, 'threads' => 2]] as $config) {
    echo "== concurrency {$config['concurrency']}, threads {$config['threads']}\n";
    $tester = new FPM\Tester(parallel_config($script, ...$config));
    parallel_start($tester);

    [$results, $elapsed] = parallel_burst($tester->getAddr(), ['id=1', 'id=2', 'id=3', 'id=4']);
    foreach ($results as $r) {
        echo 'request ', $r['id'] ?? '?', ': thread ', var_export($r['thread'] ?? null, true), ', request ', var_export($r['request'] ?? null, true), "\n";
    }

    $tester->terminate();
    $tester->expectLogTerminatingNotices();
    $tester->close();
}

?>
Done
--EXPECT--
== concurrency 4, threads 1
request 1: thread true, request true
request 2: thread true, request true
request 3: thread true, request true
request 4: thread true, request true
== concurrency 2, threads 2
request 1: thread true, request true
request 2: thread true, request true
request 3: thread true, request true
request 4: thread true, request true
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-fork.worker.src.php');
?>
