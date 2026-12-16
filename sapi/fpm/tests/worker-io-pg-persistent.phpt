--TEST--
FPM: worker mode - persistent pgsql / pdo_pgsql connections are not shared by requests that overlap
--SKIPIF--
<?php require __DIR__ . '/worker-io-pg.inc'; pgio_skipif(); if (!extension_loaded('pdo_pgsql')) die('skip pdo_pgsql required'); ?>
--FILE--
<?php

require __DIR__ . '/worker-io-pg.inc';
require_once __DIR__ . '/tester.inc';

$script = __DIR__ . '/worker-io-pg-persistent.worker.src.php';
$dsn = pgio_dsn();
file_put_contents($script, <<<PHP
<?php
while (php_worker_handle_request(function () {
    \$dsn = "$dsn";
    if (\$_GET['how'] === 'pg') {
        \$c = pg_pconnect(\$dsn);
        pg_query(\$c, 'select pg_sleep(0.5)');
        echo pg_fetch_result(pg_query(\$c, 'select pg_backend_pid()'), 0, 0);
    } else {
        \$pdo = new PDO('pgsql:' . str_replace(' ', ';', \$dsn), null, null, [PDO::ATTR_PERSISTENT => true]);
        \$pdo->query('select pg_sleep(0.5)');
        echo \$pdo->query('select pg_backend_pid()')->fetchColumn();
    }
}) ) {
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

foreach (['pg', 'pdo'] as $how) {
    $responses = $tester->multiRequest([['query' => "how=$how"], ['query' => "how=$how"]], readTimeout: 20000);
    [$a, $b] = array_map(fn ($r) => trim((string) $r->getBody()), $responses);
    echo $how, ': overlapping requests each got their own connection: ', ctype_digit($a) && ctype_digit($b) && $a !== $b ? 'yes' : "no ($a, $b)", "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
pg: overlapping requests each got their own connection: yes
pdo: overlapping requests each got their own connection: yes
Done
--CLEAN--
<?php
require_once __DIR__ . "/tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-pg-persistent.worker.src.php');
?>
