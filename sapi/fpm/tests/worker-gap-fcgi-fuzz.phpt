--TEST--
FPM: worker mode - FastCGI protocol fuzzing (every truncation point, seeded byte flips, oversize, mgmt records, idle floods, resets) leaves the child alive and nothing hangs
--SKIPIF--
<?php
include "skipif.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "tester.inc";

$iterations = (int) (getenv('FCGI_FUZZ_ITER') ?: 120);
$seed = (int) (getenv('FCGI_FUZZ_SEED') ?: 12345);

$script = __DIR__ . '/worker-gap-fcgi-fuzz.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
while (php_worker_handle_request(function () {
    usleep(($_GET['ms'] ?? 0) * 1000);
    echo json_encode(['pid' => getmypid(), 'who' => $_GET['who'] ?? '', 'len' => strlen(file_get_contents('php://input'))]);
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

$record = fn (int $type, string $data, int $id = 1, int $version = 1) =>
    pack('CCnnCC', $version, $type, $id, strlen($data), 0, 0) . $data;
$length = fn (int $n) => $n < 128 ? chr($n) : pack('N', $n | 0x80000000);
$param = fn (string $name, string $value) => $length(strlen($name)) . $length(strlen($value)) . $name . $value;
$begin = fn (int $id = 1) => $record(1, pack('nCx5', 1, 0), $id);
$valid = fn (string $who, int $ms = 0, int $id = 1, string $body = '') => $begin($id)
    . $record(4, $param('SCRIPT_FILENAME', '/x.php') . $param('REQUEST_METHOD', $body === '' ? 'GET' : 'POST')
        . $param('CONTENT_LENGTH', (string) strlen($body)) . $param('CONTENT_TYPE', 'application/octet-stream')
        . $param('QUERY_STRING', "who=$who&ms=$ms"), $id)
    . $record(4, '', $id) . (function () use ($record, $body, $id) {
        $out = '';
        foreach (str_split($body, 65535) as $chunk) {
            if ($chunk !== '') {
                $out .= $record(5, $chunk, $id);
            }
        }
        return $out . $record(5, '', $id);
    })();

$conn = fn () => stream_socket_client('tcp://' . $tester->getAddr(), $errno, $error, 5);
$exchange = function (string $bytes, float $wait = 1.0, bool $close = true) use ($conn) {
    $socket = $conn();
    @fwrite($socket, $bytes);
    stream_set_timeout($socket, (int) $wait, (int) (fmod($wait, 1) * 1e6));
    $response = @stream_get_contents($socket);
    if ($close) {
        fclose($socket);
    }
    return $response;
};
$body = fn (string $response) => preg_match('/\r\n\r\n(\{.*?\})/s', $response, $m) ? json_decode($m[1], true) : null;

$pid = $body($exchange($valid('probe'), 5))['pid'] ?? null;
echo 'probe: ', $pid ? 'ok' : 'FAILED', "\n";
$bad = [];
$maxProbe = 0.0;
$probe = function (string $label) use ($exchange, $valid, $body, &$pid, &$bad, &$maxProbe) {
    $t = hrtime(true);
    $r = $body($exchange($valid('after'), 5));
    $maxProbe = max($maxProbe, (hrtime(true) - $t) / 1e9);
    if (($r['pid'] ?? null) !== $pid) {
        $bad[] = $label . ($r === null ? ' (no answer)' : ' (other pid)');
    }
};

/* 1. the request cut off at every byte offset, then the connection closed */
$full = $valid('cut', 0, 1, str_repeat('b', 100));
for ($n = 0; $n < strlen($full); $n += 1) {
    $exchange(substr($full, 0, $n), 0.01);
    if ($n % 25 === 0) {
        $probe("cut at $n");
    }
}
$probe('after all cuts');
echo 'truncation at every offset (', strlen($full), '): ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 2. seeded random corruption of a valid request: byte flips, insertions, deletions, shuffled records */
$bad = [];
mt_srand($seed);
for ($i = 0; $i < $iterations; $i++) {
    $bytes = $valid('fuzz', 0, 1, str_repeat('c', mt_rand(0, 200)));
    $kind = mt_rand(0, 4);
    $len = strlen($bytes);
    if ($kind === 0) {
        for ($k = mt_rand(1, 6); $k > 0; $k--) {
            $bytes[mt_rand(0, $len - 1)] = chr(mt_rand(0, 255));
        }
    } elseif ($kind === 1) {
        $at = mt_rand(0, $len);
        $bytes = substr($bytes, 0, $at) . random_bytes(mt_rand(1, 40)) . substr($bytes, $at);
    } elseif ($kind === 2) {
        $at = mt_rand(0, $len - 1);
        $bytes = substr($bytes, 0, $at) . substr($bytes, $at + mt_rand(1, 30));
    } elseif ($kind === 3) {
        /* header fields: huge or zero lengths, odd padding, random types and ids */
        $bytes = $begin() . pack('CCnnCC', mt_rand(0, 2), mt_rand(0, 12), mt_rand(0, 3), mt_rand(0, 65535), mt_rand(0, 255), 0) . random_bytes(mt_rand(0, 100));
    } else {
        $records = str_split($bytes, mt_rand(1, 30));
        shuffle($records);
        $bytes = implode('', $records);
    }
    $exchange($bytes, 0.05);
    if ($i % 10 === 9) {
        $probe("fuzz iteration $i");
    }
}
$probe('after fuzz');
echo "seeded corruption ($iterations cases): ", $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 3. oversize */
$bad = [];
$r = $body($exchange($valid('bigbody', 0, 1, str_repeat('x', 8 * 1024 * 1024)), 20));
echo '8 MiB request body: ', ($r['len'] ?? null) === 8 * 1024 * 1024 ? 'received whole' : 'NOT received whole ' . json_encode($r), "\n";
$hugeParams = $begin();
for ($i = 0; $i < 40; $i++) {
    $hugeParams .= $record(4, $param('H' . $i, str_repeat('p', 60000)));
}
$exchange($hugeParams . $record(4, '') . $record(5, ''), 3);
$probe('2.4 MB of params over 40 records');
$exchange($begin() . $record(4, $param(str_repeat('n', 70000), 'v')) . $record(4, ''), 1);
$probe('one 70000-byte parameter name');
$exchange($begin() . pack('CCnnCC', 1, 4, 1, 65535, 0, 0) . str_repeat('z', 65535) . $record(4, '') . $record(5, ''), 1);
$probe('record of exactly 65535 bytes, not parseable');
echo 'oversize inputs: ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 4. management and unknown records */
$bad = [];
$exchange($record(9, $param('FCGI_MAX_CONNS', '') . $param('FCGI_MAX_REQS', '') . $param('FCGI_MPXS_CONNS', ''), 0), 0.5);
$exchange($record(11, 'xxxxxxxx', 0), 0.3);
$exchange($record(9, str_repeat($param('A', ''), 3000), 0), 0.3);
$exchange($record(6, 'stdout-from-client') . $record(7, 'stderr-from-client') . $record(3, 'endrequest-from-client'), 0.3);
$probe('management records');
echo 'management and unexpected record types: ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 5. interleaved ids on one connection, and two connections interleaved byte by byte */
$bad = [];
$a = $valid('a', 300, 1);
$b = $valid('b', 300, 2);
$socket = $conn();
foreach (str_split($a, 7) as $i => $piece) {
    @fwrite($socket, $piece);
    $bp = str_split($b, 7)[$i] ?? '';
    @fwrite($socket, $bp);
}
stream_set_timeout($socket, 3);
@stream_get_contents($socket);
fclose($socket);
$probe('interleaved ids');
$s1 = $conn();
$s2 = $conn();
foreach (str_split($valid('x1', 200), 5) as $i => $piece) {
    @fwrite($s1, $piece);
    @fwrite($s2, str_split($valid('x2', 200), 5)[$i] ?? '');
}
stream_set_timeout($s1, 5);
stream_set_timeout($s2, 5);
$ok = ($body(stream_get_contents($s1))['who'] ?? '') === 'x1' && ($body(stream_get_contents($s2))['who'] ?? '') === 'x2';
echo 'two byte-interleaved valid connections both answered: ', $ok ? 'yes' : 'NO', "\n";
echo 'interleaved ids on one connection: ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 6. a flood of idle connections (never send anything) and a stalled request; they fill the slots, and the pool recovers once they are gone */
$bad = [];
$idle = [];
for ($i = 0; $i < 200; $i++) {
    $idle[] = $conn();
}
$trickle = $conn();
@fwrite($trickle, substr($valid('t'), 0, 10));
usleep(500000);
foreach ($idle as $s) {
    fclose($s);
}
fclose($trickle);
$probe('after the idle flood');
echo 'after the flood: ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";

/* 7. reset in the middle of a request and of a response (RST, not FIN) */
$bad = [];
if (function_exists('socket_create')) {
    for ($i = 0; $i < 20; $i++) {
        $s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        socket_set_option($s, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]);
        [$h, $p] = explode(':', $tester->getAddr());
        socket_connect($s, $h, (int) $p);
        $bytes = $valid('rst', $i % 2 ? 100 : 0);
        socket_write($s, $i % 3 === 0 ? substr($bytes, 0, 40) : $bytes);
        usleep($i % 2 ? 20000 : 150000);
        socket_close($s);
    }
    $probe('resets');
    echo 'RST mid-request and mid-response: ', $bad ? 'FAILED ' . implode(', ', $bad) : 'child unchanged', "\n";
}

echo 'slowest probe under 2 s: ', $maxProbe < 2.0 ? 'yes' : 'NO ' . round($maxProbe, 2), "\n";
$tester->expectNoLogPattern('/exited on signal|SIGSEGV|segfault|Assertion|zend_mm_heap corrupted/i');

$tester->terminate();
$tester->close();

?>
Done
--EXPECTF--
probe: ok
truncation at every offset (%d): child unchanged
seeded corruption (%d cases): child unchanged
8 MiB request body: received whole
oversize inputs: child unchanged
management and unexpected record types: child unchanged
two byte-interleaved valid connections both answered: yes
interleaved ids on one connection: child unchanged
after the flood: child unchanged
RST mid-request and mid-response: child unchanged
slowest probe under 2 s: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-gap-fcgi-fuzz.worker.src.php');
?>
