--TEST--
FPM: worker mode - processes started from several threads at once (shell_exec, proc_open) do not hang the child
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$script = __DIR__ . '/worker-threads-fork.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $out = [];
    for ($i = 0; $i < 15; $i++) {
        $out[] = trim((string) shell_exec('echo shell'));
        $process = proc_open(['echo', 'proc'], [1 => ['pipe', 'w']], $pipes);
        $out[] = trim(stream_get_contents($pipes[1]));
        proc_close($process);
    }
    echo count(array_filter($out, fn ($line) => $line === 'shell' || $line === 'proc'));
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
access.log = {{FILE:LOG:ACC}}
access.format = "%m %{seconds}d"
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.threads = 3
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$clients = [];
for ($n = 0; $n < 6; $n++) {
    $clients[] = threads_send($tester->getAddr(), "n=$n");
}
echo 'all started processes ran: ', implode(',', array_map(fn ($client) => threads_body($client), $clients)), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
all started processes ran: 30,30,30,30,30,30
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-fork.worker.src.php');
?>
