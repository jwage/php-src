--TEST--
FPM: worker mode - ext-parallel: request state (output buffers, ini, headers, environment, output of the thread) stays with its request
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* A parallel thread has its own engine globals: output buffers, ini settings and
 * the rest are its own and the suspended requests of the request thread do not
 * see them. What it shares with the request thread is the SAPI's server context
 * (the extension copies it), which belongs to one request: the thread must not
 * write into that request's response, read its environment, or touch another
 * request that took the slot afterwards. */
$script = parallel_script('worker-parallel-state', <<<'BODY'
    $mode = $_GET['mode'];
    if ($mode === 'state') {
        $id = $_GET['id'];
        ob_start();
        echo "buffer-$id;";
        ini_set('precision', 10 + (int) $id);
        $runtime = new Runtime();
        $future = $runtime->run(function (string $id) {
            ob_start();
            echo 'thread-buffer;';
            $buffer = ob_get_clean();
            ini_set('precision', 3);
            usleep(200000);
            echo "thread-output-$id;";
            return [$buffer, getenv('REQUEST_METHOD'), $_SERVER['REQUEST_METHOD'] ?? null, ini_get('precision'), ob_get_level()];
        }, [$id]);
        $thread = parallel_wait($future);
        $mine = ob_get_clean();
        echo json_encode(['id' => $id, 'buffer' => $mine, 'precision' => ini_get('precision'), 'level' => ob_get_level(),
            'thread' => $thread]);
    } elseif ($mode === 'outlive') {
        // the runtime and its task outlive the request that started them
        static $keep = [];
        $runtime = new Runtime();
        $keep[] = $runtime;
        $runtime->run(function () {
            usleep(300000);
            echo 'LATE-OUTPUT;';
        });
        echo 'outlive-done';
    } elseif ($mode === 'peer') {
        // a request that takes the slot of the one above and is still running when the thread writes
        echo 'peer-1;';
        flush();
        usleep(600000);
        echo 'peer-2;';
    } elseif ($mode === 'abandon') {
        // leaves the runtime and the running task behind when it ends
        $runtime = new Runtime();
        $runtime->run(function () {
            usleep(200000);
        });
        echo 'abandon-done';
    }
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

[$results] = parallel_burst($tester->getAddr(), ['mode=state&id=1', 'mode=state&id=2', 'mode=state&id=3']);
foreach ($results as $r) {
    echo 'request ', $r['id'], ': buffer ', $r['buffer'], ', precision ', $r['precision'], ', level ', $r['level'],
        ', thread ', json_encode($r['thread']), "\n";
}

// what the threads wrote went to the child's stderr, not into any response
$tester->expectLogPattern('/child \d+ said into stderr: "thread-output-\d;/');

// the thread writes after its request is over, while another one holds the slot
echo $tester->request(query: 'mode=outlive')->getBody(), "\n";
$peer = threads_send($tester->getAddr(), 'mode=peer');
echo 'peer response: ', threads_body($peer), "\n";

// a request ends with its task still running
echo $tester->request(query: 'mode=abandon')->getBody(), "\n";
echo $tester->request(query: 'mode=abandon')->getBody(), "\n";

$tester->expectLogPattern('/child \d+ said into stderr: "LATE-OUTPUT;"/');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
request 1: buffer buffer-1;, precision 11, level 0, thread ["thread-buffer;",false,null,"3",0]
request 2: buffer buffer-2;, precision 12, level 0, thread ["thread-buffer;",false,null,"3",0]
request 3: buffer buffer-3;, precision 13, level 0, thread ["thread-buffer;",false,null,"3",0]
outlive-done
peer response: peer-1;peer-2;
abandon-done
abandon-done
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-state.worker.src.php');
?>
