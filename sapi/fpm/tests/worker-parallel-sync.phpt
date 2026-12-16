--TEST--
FPM: worker mode - ext-parallel: Sync between a request and a runtime, and the two ways it can hold the child
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* parallel\Sync is a mutex and a condition variable of the extension. The runtime thread
 * can wait on it as long as it likes: it blocks only itself. A request that waits on it
 * (wait()) or takes its mutex (__invoke()) is blocked in a pthread call the scheduler does not see:
 *  - wait() holds the thread until the notification comes (as Future::value()),
 *  - a critical section in which the request yields (usleep) keeps the mutex, which is recursive
 *    and owned by the thread, while another request of the same thread runs; that one takes the
 *    mutex too, so two requests are inside the section at once and the mutual exclusion is gone
 *    (lost updates below), with no error.
 * A critical section that does not yield, and a runtime that waits, are fine. */
$script = parallel_script('worker-parallel-sync', <<<'BODY'
    $mode = $_GET['mode'];
    $sync = new Sync(0);
    $runtime = new Runtime();

    if ($mode === 'runtime-waits') {
        // the runtime waits for the request, which polls (yields) and then notifies
        $future = $runtime->run(function (Sync $sync) {
            return $sync(function () use ($sync) {
                while ($sync->get() !== 42) {
                    $sync->wait();
                }
                return 'got ' . $sync->get();
            });
        }, [$sync]);
        usleep(300000);
        $sync(function () use ($sync) {
            $sync->set(42);
            $sync->notify();
        });
        $value = parallel_wait($future);
    } elseif ($mode === 'request-waits') {
        // the request waits for the runtime: the thread is held (no yield) until it notifies
        $future = $runtime->run(function (Sync $sync) {
            usleep(300000);
            $sync(function () use ($sync) {
                $sync->set(7);
                $sync->notify();
            });
        }, [$sync]);
        $value = $sync(function () use ($sync) {
            while ($sync->get() !== 7) {
                $sync->wait();
            }
            return 'woken ' . $sync->get();
        });
    } elseif ($mode === 'shared') {
        // one Sync for every request of the thread, a read-modify-write that yields in the middle
        $GLOBALS['shared'](function () {
            $counter = $GLOBALS['shared']->get();
            usleep(100000);
            $GLOBALS['shared']->set($counter + 1);
        });
        $value = $GLOBALS['shared']->get();
    } elseif ($mode === 'read') {
        $value = $GLOBALS['shared']->get();
    } else {
        // a critical section that yields in the middle
        $value = $sync(function () {
            usleep(300000);
            return 'inside';
        });
    }
    echo json_encode(['id' => $_GET['id'], 'value' => $value]);
BODY, '$shared = new Sync(0);');

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

foreach (['runtime-waits', 'request-waits'] as $mode) {
    [$results, $elapsed] = parallel_burst($tester->getAddr(), ["id=1&mode=$mode", "id=2&mode=$mode", "id=3&mode=$mode"]);
    echo "$mode: ", implode(',', array_column($results, 'value')), "\n";
    // 0.3 s each: together 0.3 s when they overlap, 0.9 s one after the other
    echo "$mode overlapped: ", $elapsed < 0.7 ? 'yes' : ($elapsed >= 0.85 ? 'no' : "unclear ($elapsed s)"), "\n";
}

// each request has its own Sync here: a critical section that yields is fine, the mutexes are different
[$results, $elapsed] = parallel_burst($tester->getAddr(), ['id=1&mode=section', 'id=2&mode=section', 'id=3&mode=section']);
echo 'own mutex, yielding section: ', implode(',', array_column($results, 'value')), $elapsed < 0.7 ? ' overlapped' : ' serialized', "\n";

// the same Sync for every request of the thread: its mutex is recursive and owned by the thread, so the
// requests that the scheduler runs in the middle of a critical section are let in. Three increments, one
// of them is counted.
threads_burst($tester->getAddr(), ['id=1&mode=shared', 'id=2&mode=shared', 'id=3&mode=shared']);
$counted = json_decode($tester->request(query: 'id=4&mode=read')->getBody(), true)['value'];
echo 'shared mutex, yielding section, three increments counted: ', $counted, "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
runtime-waits: got 42,got 42,got 42
runtime-waits overlapped: yes
request-waits: woken 7,woken 7,woken 7
request-waits overlapped: no
own mutex, yielding section: inside,inside,inside overlapped
shared mutex, yielding section, three increments counted: 1
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-sync.worker.src.php');
?>
