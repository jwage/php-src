--TEST--
FPM: worker mode - fastcgi_finish_request() followed by exit, an exception, a fatal error, a second call, late output: client answered once, neighbours and the child unaffected
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-gap-finish-request-edges.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    $kind = $_GET['kind'];
    if ($kind === 'plain') {
        echo 'plain ', getmypid();
        return;
    }
    echo 'early ', getmypid();
    var_dump(fastcgi_finish_request());
    usleep(200000);
    switch ($kind) {
        case 'exit': exit(0);
        case 'twice': var_dump(fastcgi_finish_request()); break;
        case 'late': echo 'LATE OUTPUT'; header('X-Late: 1'); break;
        case 'throw': throw new RuntimeException('after finish');
        case 'fatal': undefined_function_after_finish(); break;
        case 'warn': echo $undefined; trigger_error('warned after finish', E_USER_WARNING); break;
    }
    usleep(300000);
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 4
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$pid = null;
$run = function (string $kind) use ($tester, &$pid) {
    /* a neighbour that runs across the whole finish request and must be untouched */
    $both = $tester->multiRequest([
        ['query' => 'kind=' . $kind],
        ['query' => 'kind=plain', 'delay' => 100000],
    ], readTimeout: 15000);
    $body = $both[0]->getBody();
    $neighbour = $both[1]->getBody();
    preg_match('/early (\d+)/', $body, $m);
    $p = (int) ($m[1] ?? 0);
    $pid ??= $p;
    echo str_pad($kind, 6), ' client body early-only: ', preg_match('/^early \d+(bool\(true\)|bool\(false\))?$/', trim($body)) ? 'yes' : 'NO ' . json_encode($body),
        '; neighbour answered: ', str_starts_with($neighbour, 'plain') ? 'yes' : 'NO',
        '; same child: ', $p === $pid ? 'yes' : 'NO (respawned)', "\n";
};

foreach (['plain', 'late', 'twice', 'warn', 'throw', 'exit', 'fatal'] as $kind) {
    if ($kind === 'plain') { preg_match('/plain (\d+)/', $tester->request(query: 'kind=plain')->getBody(), $m); $pid = (int) $m[1]; continue; }
    $run($kind);
    /* after each: the pool still serves, nothing is stuck */
    $r = $tester->request(query: 'kind=plain');
    $ok = preg_match('/plain (\d+)/', $r->getBody(), $m);
    echo '    next request served: ', $ok ? 'yes' : 'NO', "\n";
    if (!$ok) { break; }
    $pid = (int) $m[1];
}

$tester->terminate();
$tester->close();

?>
Done
--EXPECT--
late   client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
twice  client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
warn   client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
throw  client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
exit   client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
fatal  client body early-only: yes; neighbour answered: yes; same child: yes
    next request served: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-gap-finish-request-edges.worker.src.php');
?>
