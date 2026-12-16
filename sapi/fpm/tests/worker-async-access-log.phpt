--TEST--
FPM: worker mode - the access log of overlapping requests shows each request's own address and URI
--SKIPIF--
<?php
include "skipif.inc";
FPM\Tester::skipIfIPv6IsNotSupported();
?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-access-log.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep($_GET['who'] === 'slow' ? 400000 : 50000);
    echo 'ok';
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR:IPv6:ANY}}
access.log = {{FILE:LOG:ACC}}
access.format = "%R %r %{mili}d"
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$tester->multiRequest([
    ['query' => 'who=slow', 'uri' => '/slow', 'address' => '127.0.0.1'],
    ['query' => 'who=fast', 'uri' => '/fast', 'address' => '[::1]', 'delay' => 100000],
], readTimeout: 10000);

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();
ob_start();
$tester->printAccessLog();
$ms = [];
foreach (explode("\n", trim(ob_get_clean())) as $line) {
    [$address, $uri, $took] = explode(' ', $line);
    echo $address, ' ', $uri, "\n";
    $ms[$uri] = (int) $took;
}
/* no absolute limit for the fast request: a loaded machine can stall it for any time. The slow one
 * slept for 400 ms, so it cannot be shorter, and the fast one started 100 ms after it and slept less. */
echo 'slow slept: ', $ms['/slow'] >= 400 ? 'yes' : 'no', "\n";
echo 'fast request is shorter: ', $ms['/fast'] < $ms['/slow'] ? 'yes' : 'no', "\n";
?>
Done
--EXPECT--
::1 /fast
127.0.0.1 /slow
slow slept: yes
fast request is shorter: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-access-log.worker.src.php');
?>
