--TEST--
FPM: worker mode - ext-parallel: persistent pgsql and pdo_pgsql connections inside a parallel thread are the thread's own, do not block the request thread and close with the runtime
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable();
if (!extension_loaded('pgsql') || !extension_loaded('pdo_pgsql')) die('skip pgsql and pdo_pgsql required');
if (!getenv('PGSQL_TEST_CONNSTR')) die('skip PGSQL_TEST_CONNSTR is not set');
?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* The list of persistent resources belongs to the thread (ZTS): a parallel runtime has one of its own,
 * so it never shares a connection with the request thread or with another runtime, a connection it opens
 * stays for its next tasks and is closed when its thread ends. The thread blocks in libpq on its own
 * (no hook there: the scheduler is the request thread's), so other requests keep running. */
$dsn = getenv('PGSQL_TEST_CONNSTR');
$script = parallel_script('worker-parallel-pgsql', <<<BODY
    \$dsn = "$dsn";
    \$pdoDsn = 'pgsql:' . str_replace(' ', ';', \$dsn);
    \$task = function (string \$dsn, string \$pdoDsn, float \$sleep) {
        \$pg = pg_pconnect(\$dsn);
        \$pgPid = (int) pg_fetch_result(pg_query(\$pg, 'select pg_backend_pid()'), 0, 0);
        \$pdo = new PDO(\$pdoDsn, null, null, [PDO::ATTR_PERSISTENT => true]);
        \$pdoPid = (int) \$pdo->query('select pg_backend_pid()')->fetchColumn();
        if (\$sleep > 0) {
            pg_query(\$pg, "select pg_sleep(\$sleep)");
        }
        return [\$pgPid, \$pdoPid];
    };
    \$mode = \$_GET['mode'];
    if (\$mode === 'pids') {
        \$pg = pg_pconnect(\$dsn);
        \$own = (int) pg_fetch_result(pg_query(\$pg, 'select pg_backend_pid()'), 0, 0);
        \$first = new Runtime();
        [\$a1, \$b1] = parallel_wait(\$first->run(\$task, [\$dsn, \$pdoDsn, 0.0]));
        [\$a2, \$b2] = parallel_wait(\$first->run(\$task, [\$dsn, \$pdoDsn, 0.0]));
        \$second = new Runtime();
        [\$a3, \$b3] = parallel_wait(\$second->run(\$task, [\$dsn, \$pdoDsn, 0.0]));
        \$first->close();
        \$second->close();
        // the backends of the closed runtimes go away with their connections
        \$gone = false;
        for (\$i = 0; \$i < 50 && !\$gone; \$i++) {
            \$left = (int) pg_fetch_result(pg_query(\$pg, "select count(*) from pg_stat_activity where pid in (\$a1, \$b1, \$a3, \$b3)"), 0, 0);
            \$gone = \$left === 0;
            \$gone || usleep(100000);
        }
        echo json_encode([
            'distinct' => count(array_unique([\$own, \$a1, \$b1, \$a3, \$b3])) === 5,
            'kept_by_the_runtime' => \$a1 === \$a2 && \$b1 === \$b2,
            'closed_with_the_thread' => \$gone,
        ]);
    } else {
        \$runtime = new Runtime();
        [\$pgPid] = parallel_wait(\$runtime->run(\$task, [\$dsn, \$pdoDsn, 0.4]));
        echo json_encode(['value' => 'done']);
    }
BODY);

$tester = new FPM\Tester(parallel_config($script, concurrency: 4, threads: 1));
parallel_start($tester);

$answer = json_decode($tester->request(query: 'mode=pids')->getBody(), true);
echo 'own connection in the request, the runtimes and the pdo ones are all different: ', var_export($answer['distinct'] ?? null, true), "\n";
echo 'a runtime keeps its connections for its next task: ', var_export($answer['kept_by_the_runtime'] ?? null, true), "\n";
echo 'the connections of a closed runtime are closed: ', var_export($answer['closed_with_the_thread'] ?? null, true), "\n";

// three requests, each with a query that takes 0.4 s in its own thread: together 0.4 s, not 1.2 s
[$results, $elapsed] = parallel_burst($tester->getAddr(), ['mode=sleep&id=1', 'mode=sleep&id=2', 'mode=sleep&id=3']);
echo 'three slow queries in runtimes: ', implode(',', array_column($results, 'value')), $elapsed < 0.9 ? ', overlapped' : ", serialized ($elapsed s)", "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
own connection in the request, the runtimes and the pdo ones are all different: true
a runtime keeps its connections for its next task: true
the connections of a closed runtime are closed: true
three slow queries in runtimes: done,done,done, overlapped
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-pgsql.worker.src.php');
?>
