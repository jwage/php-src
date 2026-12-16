--TEST--
FPM: worker mode - ext-parallel: a thread that outlives its request cannot write into the next request that uses the same connection object
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* Worker mode without concurrency: every request is read into the same
 * fcgi_request. ext-parallel gives its threads a copy of the pointer when the
 * runtime is created, so a thread that is still running when the next request is
 * served would write into that request's response (or, before the headers, make
 * it invalid). The output of a thread that is not a request thread goes to the
 * child's stderr. */
$script = parallel_script('worker-parallel-outlive', <<<'BODY'
    if ($_GET['mode'] === 'start') {
        static $keep = [];
        $keep[] = $runtime = new Runtime();
        $runtime->run(function () {
            usleep(300000);
            echo 'LATE-OUTPUT;';
            error_log('thread error log');
            trigger_error('thread warning', E_USER_WARNING);
        });
        echo 'started';
    } else {
        echo 'peer-1;';
        flush();
        usleep(700000);
        echo 'peer-2;';
    }
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 1, threads: 1));
parallel_start($tester);

echo $tester->request(query: 'mode=start')->getBody(), "\n";
echo 'peer: ', $tester->request(query: 'mode=peer')->getBody(), "\n";
$tester->expectLogPattern('/said into stderr: "LATE-OUTPUT;/');

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
started
peer: peer-1;peer-2;
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-outlive.worker.src.php');
?>
