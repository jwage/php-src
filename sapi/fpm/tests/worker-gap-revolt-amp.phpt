--TEST--
FPM: worker mode - Revolt and Amp run to completion inside a request while the scheduler serves other requests (composer packages in REVOLT_AMP_VENDOR)
--SKIPIF--
<?php
include "skipif.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
if (!is_file((getenv('REVOLT_AMP_VENDOR') ?: '') . '/autoload.php')) die("skip set REVOLT_AMP_VENDOR to a composer vendor dir with revolt/event-loop and amphp/amp 3");
?>
--FILE--
<?php

require_once "tester.inc";

$vendor = getenv('REVOLT_AMP_VENDOR');
$script = __DIR__ . '/worker-gap-revolt-amp.worker.src.php';
file_put_contents($script, <<<PHP
<?php
require '$vendor/autoload.php';
use Revolt\\EventLoop;
use function Amp\\async;
use function Amp\\delay;
use Amp\\Future;
while (php_worker_handle_request(function () {
    \$kind = \$_GET['kind'];
    \$t = microtime(true);
    switch (\$kind) {
        case 'fast':
            echo 'fast';
            return;
        case 'sleep':
            usleep(1000000);
            echo 'sleep';
            return;
        case 'revolt': /* a timer, run to completion inside the request */
            EventLoop::delay(1.0, function () use (&\$done) { \$done = true; });
            EventLoop::run();
            echo 'revolt done=', var_export(\$done, true);
            return;
        case 'amp': /* fibers + delay + await, five at once */
            \$futures = [];
            for (\$i = 0; \$i < 5; \$i++) {
                \$futures[] = async(function () use (\$i) { delay(0.5); return \$i; });
            }
            echo 'amp ', implode(',', Future\\await(\$futures));
            return;
        case 'revolt-stream': /* a stream watcher on a socket pair, fed by a timer */
            [\$a, \$b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_blocking(\$a, false);
            stream_set_blocking(\$b, false);
            EventLoop::delay(0.5, function () use (\$b) { fwrite(\$b, 'ping'); });
            EventLoop::onReadable(\$a, function (\$id, \$s) use (&\$got) { \$got = fread(\$s, 10); EventLoop::cancel(\$id); });
            EventLoop::run();
            echo 'stream ', \$got;
            return;
        case 'amp-usleep': /* three Amp fibers that block in usleep() (no Amp delay) */
            \$futures = [];
            for (\$i = 0; \$i < 3; \$i++) {
                \$futures[] = async(function () use (\$i) { usleep(500000); return \$i; });
            }
            echo 'amp-usleep ', implode(',', Future\\await(\$futures));
            return;
        case 'bleedA': /* leaves a timer in the shared loop and returns without running it */
            EventLoop::delay(0.3, function () { \$GLOBALS['fired'][] = 'A-timer ran under ' . (\$_GET['kind'] ?? '?'); });
            echo 'bleedA registered';
            return;
        case 'bleedB': /* a later request runs the loop: the earlier request's timer fires inside it */
            EventLoop::delay(0.6, function () {});
            EventLoop::run();
            echo 'bleedB ', json_encode(\$GLOBALS['fired'] ?? []);
            return;
        case 'suspension': /* Fiber::suspend from a request into Revolt's suspension */
            \$s = EventLoop::getSuspension();
            EventLoop::delay(0.5, fn () => \$s->resume('resumed'));
            echo 'suspension ', \$s->suspend();
            return;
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

function send(string $address, string $query)
{
    $record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    $client = stream_socket_client("tcp://$address");
    $params = $pair('SCRIPT_FILENAME', '/x.php') . $pair('REQUEST_METHOD', 'GET') . $pair('QUERY_STRING', $query);
    fwrite($client, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    stream_set_blocking($client, false);

    return $client;
}
function send_blocking(string $address, string $query)
{
    $c = send($address, $query);
    stream_set_blocking($c, true);
    stream_set_timeout($c, 20);

    return $c;
}
function body(string $data): string
{
    $out = '';
    for ($o = 0; $o + 8 <= strlen($data);) {
        $h = unpack('Cv/Ct/nid/nlen/Cpad', substr($data, $o, 8));
        if ($h['t'] === 6) {
            $out .= substr($data, $o + 8, $h['len']);
        }
        $o += 8 + $h['len'] + $h['pad'];
    }
    $p = strpos($out, "\r\n\r\n");

    return trim($p === false ? $out : substr($out, $p + 4));
}

/* the main request, and 100 ms later three fast neighbours; time each answer */
foreach (['sleep', 'revolt', 'amp', 'amp-usleep', 'revolt-stream', 'suspension'] as $kind) {
    $t0 = hrtime(true);
    $conns = ['main' => send($tester->getAddr(), "kind=$kind")];
    usleep(100000);
    foreach ([1, 2, 3] as $i) {
        $conns["n$i"] = send($tester->getAddr(), 'kind=fast');
    }
    $data = array_fill_keys(array_keys($conns), '');
    $done = [];
    while (count($done) < 4 && (hrtime(true) - $t0) / 1e9 < 20) {
        $r = array_filter($conns, fn ($k) => !isset($done[$k]), ARRAY_FILTER_USE_KEY);
        $w = $e = null;
        stream_select($r, $w, $e, 0, 50000);
        foreach ($r as $k => $c) {
            $data[$k] .= fread($c, 65536);
            if (feof($c)) {
                $done[$k] = (hrtime(true) - $t0) / 1e9;
            }
        }
    }
    $nMax = max($done['n1'] ?? 99, $done['n2'] ?? 99, $done['n3'] ?? 99);
    echo str_pad($kind, 14), 'main: ', substr(strtok(strip_tags(body($data['main'])), "\n"), 0, 90), "\n";
    echo '    neighbours: ', body($data['n1']), ',', body($data['n2']), ',', body($data['n3']),
        '; held up by the main request: ', $nMax > 0.5 ? 'YES ' . round($nMax, 1) . ' s' : 'no', "\n";
    if ($kind === 'amp-usleep') {
        /* usleep() in three Amp fibers: each suspends the whole request, so they do not overlap */
        echo '    the three usleep fibers ran one after the other (>= 1.4 s): ', ($done['main'] ?? 0) >= 1.4 ? 'yes' : 'no', "\n";
    }
}
/* a timer left in the loop by one request runs inside a later request's run() */
$a = body(stream_get_contents(send_blocking($tester->getAddr(), 'kind=bleedA')));
$b = body(stream_get_contents(send_blocking($tester->getAddr(), 'kind=bleedB')));
echo "bleed: $a / $b\n";
$tester->terminate();
$tester->close();
?>
--EXPECT--
sleep         main: sleep
    neighbours: fast,fast,fast; held up by the main request: no
revolt        main: revolt done=true
    neighbours: fast,fast,fast; held up by the main request: no
amp           main: amp 0,1,2,3,4
    neighbours: fast,fast,fast; held up by the main request: no
amp-usleep    main: amp-usleep 0,1,2
    neighbours: fast,fast,fast; held up by the main request: no
    the three usleep fibers ran one after the other (>= 1.4 s): yes
revolt-stream main: stream ping
    neighbours: fast,fast,fast; held up by the main request: no
suspension    main: suspension resumed
    neighbours: fast,fast,fast; held up by the main request: no
bleed: bleedA registered / bleedB ["A-timer ran under bleedB"]
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-gap-revolt-amp.worker.src.php');
?>
