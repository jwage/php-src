--TEST--
FPM: worker mode - ext-parallel: Events::poll() yields with a blocker and holds up the others without one
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* parallel\Events::poll() in its blocking mode is not a condition wait: it checks the
 * futures and channels in a loop and, with nothing ready, calls the "blocker" if one is
 * set, otherwise libc's usleep(1) now and then. The blocker is PHP code, so a
 * usleep() in it is the yielding wait: the other requests of the thread run while a
 * request polls. Without a blocker the request spins and holds the thread. */
$script = parallel_script('worker-parallel-events', <<<'BODY'
    $mode = $_GET['mode'];
    $runtime = new Runtime();
    $future = $runtime->run(function () {
        usleep(400000);
        return 'task';
    });
    $channel = new Channel();
    $events = new Events();
    $events->addFuture('future', $future);

    if ($mode === 'timeout') {
        // nothing arrives on this channel: the timeout ends the poll
        $events->remove('future');
        $events->addChannel($channel);
        $events->setTimeout(300000);
    }
    if ($mode === 'blocker' || $mode === 'timeout') {
        $events->setBlocker(function () {
            usleep(1000);
            return false;
        });
    }
    if ($mode === 'nonblocking') {
        $events->setBlocking(false);
        $polls = 0;
        while (!($event = $events->poll())) {
            $polls++;
            usleep(1000);
        }
        echo json_encode(['id' => $_GET['id'], 'value' => $event->value, 'yielded' => $polls > 10]);
        return;
    }
    try {
        $event = $events->poll();
        echo json_encode(['id' => $_GET['id'], 'value' => $event ? $event->value : null]);
    } catch (\Throwable $e) {
        echo json_encode(['id' => $_GET['id'], 'value' => get_class($e)]);
    }
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

foreach (['blocker', 'nonblocking', 'plain'] as $mode) {
    [$results, $elapsed] = parallel_burst($tester->getAddr(), ["id=1&mode=$mode", "id=2&mode=$mode", "id=3&mode=$mode"]);
    echo "$mode: ", implode(',', array_column($results, 'value')), $mode === 'nonblocking' ? ' ' . implode(',', array_map('json_encode', array_column($results, 'yielded'))) : '', "\n";
    // each task takes 0.4 s: overlapped it is one 0.4 s, one after the other 1.2 s
    // without a blocker the poll spins in the thread: one after the other
    echo "$mode overlapped: ", $elapsed < 0.9 ? 'yes' : ($elapsed >= 1.1 ? 'no' : "unclear ($elapsed s)"), "\n";
}

$answer = threads_body(threads_send($tester->getAddr(), 'id=4&mode=timeout'));
echo 'timeout: ', $answer, "\n";
echo 'alive: ', $tester->request(query: 'id=9&mode=blocker')->getBody() !== '' ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
blocker: task,task,task
blocker overlapped: yes
nonblocking: task,task,task true,true,true
nonblocking overlapped: yes
plain: task,task,task
plain overlapped: no
timeout: {"id":"4","value":"parallel\\Events\\Error\\Timeout"}
alive: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-events.worker.src.php');
?>
