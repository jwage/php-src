--TEST--
FPM: worker mode - dns_get_record(), dns_check_record() and getmxrr() let the other requests run, and a request that leaves mid-lookup does not block the child
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
if (!worker_io_shim(sys_get_temp_dir())) die("skip no C compiler for the slow resolver shim (not in a sanitizer build)");
?>
--FILE--
<?php

require_once "worker-io.inc";

putenv('LD_PRELOAD=' . worker_io_shim(__DIR__));
putenv('IOSHIM_MS=2000');

foreach (['dns_get_record' => 'var_dump(dns_get_record("slow.invalid", DNS_A));',
          'dns_check_record' => 'var_dump(dns_check_record("slow.invalid", "A"));',
          'getmxrr' => 'var_dump(getmxrr("slow.invalid", $h));'] as $name => $code) {
    $r = worker_io_overlap($code);
    echo $name, ': served meanwhile: ', worker_io_served_meanwhile($r), "\n";
}

/* the client of a request leaves while the lookup runs (a lookup that takes 4s) */
putenv('IOSHIM_MS=4000');
$script = __DIR__ . '/worker-io-dns-abort.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'slow') {
        dns_get_record('slow.invalid', DNS_A);
        return;
    }
    echo 'quick';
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
clear_env = no
worker.script = $script
worker.concurrency = 4
EOT;
$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

function record(int $type, string $body): string
{
    return pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
}
function pair(string $name, string $value): string
{
    return chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}

$client = stream_socket_client('tcp://' . $tester->getAddr());
$params = pair('SCRIPT_FILENAME', '/x.php') . pair('REQUEST_METHOD', 'GET') . pair('QUERY_STRING', 'who=slow')
    . pair('SERVER_PROTOCOL', 'HTTP/1.1') . pair('REQUEST_URI', '/x.php?who=slow');
fwrite($client, record(1, pack('nCx5', 1, 0)) . record(4, $params) . record(4, '') . record(5, ''));
usleep(500000);
fclose($client);
usleep(200000);

$start = hrtime(true);
$body = trim(preg_replace('/[^[:print:]]/', '', $tester->request(query: 'who=quick')->getBody()));
$took = (hrtime(true) - $start) / 1e9;
echo 'answer: ', $body, "\n";
echo 'child not blocked by the abandoned lookup: ', $took < 2.5 ? 'yes' : "no ($took s)", "\n";

$tester->terminate();
$tester->close();
putenv('LD_PRELOAD');

?>
Done
--EXPECT--
dns_get_record: served meanwhile: yes
dns_check_record: served meanwhile: yes
getmxrr: served meanwhile: yes
answer: quick
child not blocked by the abandoned lookup: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-shim.c');
@unlink(__DIR__ . '/worker-io-shim.so');
@unlink(__DIR__ . '/worker-io-dns-abort.worker.src.php');
?>
