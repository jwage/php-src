--TEST--
FPM: worker mode - a slow name lookup does not hold up other requests (opt in: needs a resolver that does not answer)
--SKIPIF--
<?php
include "skipif.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
if (!getenv('TEST_FPM_SLOW_DNS')) die("skip set TEST_FPM_SLOW_DNS=1 with an unreachable nameserver in /etc/resolv.conf and RES_OPTIONS=timeout:1 attempts:1");
?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-dns.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['how'] === 'byname') {
        gethostbyname('slow.lookup.invalid');
    } elseif ($_GET['how'] === 'connect') {
        @fsockopen('slow.lookup.invalid', 80, $errno, $errstr, 5);
    } elseif ($_GET['how'] === 'record') {
        @dns_get_record('slow.lookup.invalid', DNS_A);
    }
    echo microtime(true);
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
env[RES_OPTIONS] = timeout:1 attempts:1
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

$hows = ['byname', 'connect', 'record', 'quick'];
$start = microtime(true);
$responses = $tester->multiRequest(array_map(fn ($h) => ['query' => "how=$h"], $hows), readTimeout: 30000);
$end = fn ($r) => (float) preg_replace('/[^0-9.]/', '', substr(trim($r->getBody()), -18));
$quick = $end($responses[3]);
foreach (['byname', 'connect', 'record'] as $i => $how) {
    echo $how, ' finished after the quick request: ', $end($responses[$i]) > $quick + 0.5 ? 'yes' : 'no', "\n";
}

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
byname finished after the quick request: yes
connect finished after the quick request: yes
record finished after the quick request: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-dns.worker.src.php');
?>
