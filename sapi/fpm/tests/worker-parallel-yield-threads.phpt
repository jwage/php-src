--TEST--
FPM: worker mode - ext-parallel with worker.threads: a yielding poll for a future lets the other requests of every thread run
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* every request runs a blocking call (sleep) in its own parallel\Runtime and polls
 * for the result with usleep(): the wait gives way to the other requests of the child */
$script = parallel_script('worker-parallel-yield-threads', <<<'BODY'
    $start = hrtime(true);
    $runtime = new Runtime();
    $future = $runtime->run(function () {
        usleep(500000);
        return 'blocked';
    });
    $value = parallel_wait($future);
    echo json_encode(['id' => $_GET['id'], 'value' => $value, 'start' => $start, 'end' => hrtime(true)]);
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 2, threads: 2));
parallel_start($tester);

[$results, $elapsed] = parallel_burst($tester->getAddr(), ['id=1', 'id=2', 'id=3', 'id=4']);

echo 'values: ', implode(',', array_column($results, 'value')), "\n";
echo 'overlapped: ', max(array_column($results, 'start')) < min(array_column($results, 'end')) ? 'yes' : 'no', "\n";
// four 500 ms blocks one after the other would take 2 s
echo 'about one block: ', $elapsed < 1.3 ? 'yes' : "no ($elapsed s)", "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
values: blocked,blocked,blocked,blocked
overlapped: yes
about one block: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-yield-threads.worker.src.php');
?>
