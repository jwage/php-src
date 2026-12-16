--TEST--
FPM: worker mode - ext-parallel: request_terminate_timeout with a runtime that runs on past the limit
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* A request that waits for a task of a parallel runtime for longer than
 * request_terminate_timeout. With worker.concurrency 1 the master ends the child
 * (it is blocked in value() or polling, either way); with a higher concurrency the child
 * ends the request itself, and the script is restarted, which destroys the Runtime: its
 * destructor waits for the task, so the child is held up until the task is over. */
$script = parallel_script('worker-parallel-terminate', <<<'BODY'
    if ($_GET['mode'] === 'quick') {
        echo json_encode(['pid' => getmypid()]);
        return;
    }
    $runtime = new Runtime();
    $future = $runtime->run(function (int $ms) {
        $end = hrtime(true) + $ms * 1000000;
        while (hrtime(true) < $end) {
            usleep(1000);
        }
    }, [$_GET['mode'] === 'long' ? 3500 : 100000]);
    if ($_GET['mode'] === 'value') {
        $future->value();
    } else {
        parallel_wait($future);
    }
BODY);

function terminate_run(string $script, string $mode, int $concurrency): void
{
    echo "== $mode, concurrency $concurrency\n";
    $tester = new FPM\Tester(parallel_config($script, $concurrency, 1, "request_terminate_timeout = 2"));
    parallel_start($tester);
    $pid = json_decode($tester->request(query: 'mode=quick')->getBody(), true)['pid'];

    $started = hrtime(true);
    $answer = threads_body(threads_send($tester->getAddr(), "mode=$mode"));
    echo 'request answered: ', $answer === '' ? 'no' : 'yes', ', ended after the limit: ', (hrtime(true) - $started) / 1e9 >= 1.9 ? 'yes' : 'no', "\n";

    $after = null;
    for ($try = 0; $try < 50 && $after === null; $try++) {
        $client = threads_send($tester->getAddr(), 'mode=quick');
        $body = json_decode(threads_body($client), true);
        $after = $body['pid'] ?? null;
        $after === null && usleep(200000);
    }
    echo 'child answers again: ', $after ? 'yes' : 'no', ', ';
    echo $after === $pid ? "same child\n" : "new child\n";
    $tester->terminate();
    $tester->close();
}

// the master ends the child
terminate_run($script, 'value', 1);
terminate_run($script, 'poll', 1);
// the child ends the request; the task is over after 3.5 s, then the script restarts in the same child
terminate_run($script, 'long', 3);

?>
Done
--EXPECT--
== value, concurrency 1
request answered: no, ended after the limit: yes
child answers again: yes, new child
== poll, concurrency 1
request answered: no, ended after the limit: yes
child answers again: yes, new child
== long, concurrency 3
request answered: no, ended after the limit: yes
child answers again: yes, same child
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-terminate.worker.src.php');
?>
