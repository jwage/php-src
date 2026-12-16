<?php
require '/tmp/react/vendor/autoload.php';
require '/scratch/reactio/scheduler.php';
use React\EventLoop\Loop;
use function React\Promise\all;

$mode = $argv[1] ?? 'react';   // react | blocking
$n = 10;
$work = function (int $i) {
    $t = hrtime(true);
    usleep(200000);                                                   // sleep
    $a = file_get_contents('http://127.0.0.1:8081/slow.php');         // http stream wrapper
    $ch = curl_init('http://127.0.0.1:8081/slow.php'); curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    $b = curl_exec($ch);                                              // curl
    $pdo = new PDO('pgsql:host=fpma-pg;dbname=postgres', 'postgres');
    $c = $pdo->query('SELECT pg_sleep(0.2), 7 AS n')->fetch(PDO::FETCH_ASSOC)['n'];  // PDO pgsql
    $p = proc_open(['sleep', '0.2'], [1 => ['pipe', 'w']], $pipes); $d = stream_get_contents($pipes[1]); proc_close($p); // pipe read
    return [$i, $a . '|' . $b . '|' . $c, round((hrtime(true) - $t) / 1e9, 2)];
};
$start = hrtime(true);
if ($mode === 'react') {
    install_react_scheduler();
    $ps = [];
    for ($i = 0; $i < $n; $i++) $ps[] = spawn(fn() => $work($i));
    all($ps)->then(function ($res) use ($start) {
        foreach ($res as $r) echo "req {$r[0]}: {$r[1]} in {$r[2]}s\n";
        echo "TOTAL ", round((hrtime(true) - $start) / 1e9, 2), "s for $GLOBALS[n] requests (each is ~1.0s of waiting)\n";
        Loop::stop();
    });
    Loop::run();
} else {
    foreach (range(0, $n - 1) as $i) { $r = $work($i); echo "req {$r[0]}: {$r[1]} in {$r[2]}s\n"; }
    echo "TOTAL ", round((hrtime(true) - $start) / 1e9, 2), "s for $n requests\n";
}
