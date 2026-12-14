--TEST--
FPM: worker mode - ext-parallel: Future::value() and Channel::recv() block the whole child (documented limit)
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* The two waits that ext-parallel offers for a result are pthread condition
 * variables inside the extension: the scheduler does not see them, so a request
 * that waits that way holds up every request of its thread. This test pins the behaviour so
 * that a change in either side is noticed; if ext-parallel waits through
 * php_offload_run() one day, the "serialized" lines become "overlapped". */
$script = parallel_script('worker-parallel-blocking-wait', <<<'BODY'
    $start = hrtime(true);
    $runtime = new Runtime();
    if ($_GET['how'] === 'value') {
        $future = $runtime->run(function () {
            usleep(400000);
            return 'x';
        });
        $value = $future->value();
    } else {
        $channel = new Channel(1);
        $runtime->run(function (Channel $channel) {
            usleep(400000);
            $channel->send('x');
        }, [$channel]);
        $value = $channel->recv();
    }
    echo json_encode(['id' => $_GET['id'], 'value' => $value, 'start' => $start, 'end' => hrtime(true)]);
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

foreach (['value', 'recv'] as $how) {
    [$results, $elapsed] = parallel_burst($tester->getAddr(), ["id=1&how=$how", "id=2&how=$how", "id=3&how=$how"]);
    echo "$how: ", implode(',', array_column($results, 'value')), "\n";
    // each blocks the child for 400 ms; three of them one after the other take 1.2 s
    echo "$how serialized: ", $elapsed >= 1.1 ? 'yes' : "no ($elapsed s)", "\n";
}

// the child still works afterwards
echo 'alive: ', $tester->request(query: 'id=9&how=value')->getBody() !== '' ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
value: x,x,x
value serialized: yes
recv: x,x,x
recv serialized: yes
alive: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-blocking-wait.worker.src.php');
?>
