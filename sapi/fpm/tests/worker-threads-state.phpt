--TEST--
FPM: worker mode - with threads, globals and statics belong to the thread, the working directory too
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-threads.inc"; threads_skip_unless_zts(); ?>
--FILE--
<?php

require_once "worker-threads.inc";

$base = __DIR__ . '/worker-threads-state.dir';
@mkdir("$base/one", 0777, true);
@mkdir("$base/two", 0777, true);
$script = __DIR__ . '/worker-threads-state.worker.src.php';
file_put_contents($script, <<<PHP
<?php
\$boot = bin2hex(random_bytes(4));
function counter(): int { static \$n = 0; return ++\$n; }
\$GLOBALS['mine'] = \$boot;
while (php_worker_handle_request(function () use (\$boot) {
    \$dir = '$base/' . \$_GET['dir'];
    chdir(\$dir);
    usleep(300000);
    echo json_encode([
        'boot' => \$boot,
        'static' => counter(),
        'global_is_mine' => \$GLOBALS['mine'] === \$boot,
        // relative paths follow the thread's own directory
        'cwd' => basename(getcwd()),
        'relative' => file_exists('marker-' . \$_GET['dir']),
        'shell' => basename(trim((string) shell_exec('pwd'))),
        'umask' => umask(),
    ]);
})) {
}
PHP);
touch("$base/one/marker-one");
touch("$base/two/marker-two");

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.threads = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$answers = threads_burst($tester->getAddr(), ['dir=one', 'dir=two']);
usort($answers, fn ($x, $y) => $x['cwd'] <=> $y['cwd']);
foreach ($answers as $answer) {
    echo $answer['cwd'], ': relative ', $answer['relative'] ? 'found' : 'missing', ', shell in ', $answer['shell'],
        ', own global ', $answer['global_is_mine'] ? 'yes' : 'no', ', static ', $answer['static'], "\n";
}
echo 'two threads: ', $answers[0]['boot'] !== $answers[1]['boot'] ? 'yes' : 'no', "\n";
echo 'one umask: ', $answers[0]['umask'] === $answers[1]['umask'] ? 'yes' : 'no', "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
one: relative found, shell in one, own global yes, static 1
two: relative found, shell in two, own global yes, static 1
two threads: yes
one umask: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-threads-state.worker.src.php');
@unlink(__DIR__ . '/worker-threads-state.dir/one/marker-one');
@unlink(__DIR__ . '/worker-threads-state.dir/two/marker-two');
@rmdir(__DIR__ . '/worker-threads-state.dir/one');
@rmdir(__DIR__ . '/worker-threads-state.dir/two');
@rmdir(__DIR__ . '/worker-threads-state.dir');
?>
