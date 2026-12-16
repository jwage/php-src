--TEST--
FPM: worker mode - ext-parallel: blocking IO inside the parallel thread (sleep, select, sockets, flock, dns, curl, files, processes) works and does not stop the other requests
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); if (!extension_loaded('curl')) die('skip curl'); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* The IO wait hook is process wide and the handler is called by the parallel
 * thread too, which has no scheduler: there the hook must be a plain blocking
 * wait. Every mode runs in the parallel thread; three requests run the same
 * mode at the same time and must finish in about one block (300 ms; one after the other they take 0.9 s), which they do when
 * the thread blocks only itself and the request thread keeps scheduling. */
$script = parallel_script('worker-parallel-thread-io', <<<'BODY'
    $runtime = new Runtime();
    $future = $runtime->run(function (string $mode, int $port, string $lock) {
        switch ($mode) {
            case 'usleep':
                usleep(300000);
                return 'ok';
            case 'nanosleep':
                return time_nanosleep(0, 300000000) === true ? 'ok' : 'no';
            case 'select':
                [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $read = [$a];
                $write = $except = null;
                return 'select ' . stream_select($read, $write, $except, 0, 300000);
            case 'socket-timeout':
                [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                stream_set_timeout($a, 0, 300000);
                return 'read ' . var_export(fread($a, 10), true);
            case 'flock':
                $handle = fopen($lock, 'r');
                $locked = flock($handle, LOCK_SH);
                fclose($handle);
                return 'flock ' . var_export($locked, true);
            case 'dns':
                return implode(',', array_unique(gethostbynamel('localhost')));
            case 'curl':
                $ch = curl_init("http://127.0.0.1:$port/");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                return 'curl ' . curl_exec($ch);
            case 'curl-multi':
                $ch = curl_init("http://127.0.0.1:$port/");
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                $multi = curl_multi_init();
                curl_multi_add_handle($multi, $ch);
                do {
                    curl_multi_exec($multi, $running);
                    if ($running) {
                        curl_multi_select($multi, 1);
                    }
                } while ($running);
                return 'curl-multi ' . curl_multi_getcontent($ch);
            case 'http':
                return 'http ' . file_get_contents("http://127.0.0.1:$port/");
            case 'fsockopen':
                $socket = fsockopen('127.0.0.1', $port);
                fwrite($socket, "GET / HTTP/1.0\r\n\r\n");
                return 'fsockopen ' . substr(stream_get_contents($socket), -7);
            case 'file':
                return 'file ' . (strlen(file_get_contents(__FILE__)) > 0 ? 'read' : 'empty');
            case 'exec':
                exec('sleep 0.3; echo child', $output);
                return 'exec ' . implode('', $output);
            case 'proc_open':
                $process = proc_open(['sh', '-c', 'sleep 0.3; echo proc'], [1 => ['pipe', 'w']], $pipes);
                $output = stream_get_contents($pipes[1]);
                proc_close($process);
                return 'proc_open ' . trim($output);
            case 'popen':
                $pipe = popen('sleep 0.3; echo popen', 'r');
                $output = stream_get_contents($pipe);
                pclose($pipe);
                return 'popen ' . trim($output);
        }
    }, [$_GET['mode'], (int) ($_GET['port'] ?? 0), $_GET['lock'] ?? '']);
    echo json_encode(['value' => parallel_wait($future)]);
BODY);

[$server, $port] = parallel_slow_server(300);
$lock = tempnam(sys_get_temp_dir(), 'parallel-lock');

// one child with concurrency, then one child with threads that each have a scheduler
foreach ([['concurrency' => 4, 'threads' => 1], ['concurrency' => 2, 'threads' => 2]] as $config) {
    echo "== concurrency {$config['concurrency']}, threads {$config['threads']}\n";
    $tester = new FPM\Tester(parallel_config($script, ...$config));
    parallel_start($tester);

    $modes = ['usleep', 'nanosleep', 'select', 'socket-timeout', 'flock', 'dns', 'curl', 'curl-multi', 'http', 'fsockopen',
        'file', 'exec', 'proc_open', 'popen'];
    foreach ($modes as $mode) {
        $query = "mode=$mode&port=$port&lock=" . urlencode($lock);
        $held = null;
        if ($mode === 'flock') {
            // the lock is held for 300 ms, the threads wait for it without a scheduler
            $held = fopen($lock, 'r');
            flock($held, LOCK_EX);
        }
        $started = hrtime(true);
        $clients = [];
        for ($i = 0; $i < 3; $i++) {
            $clients[] = threads_send($tester->getAddr(), $query);
        }
        if ($held) {
            usleep(300000);
            fclose($held);
        }
        $values = array_map(fn ($client) => json_decode(threads_body($client), true)['value'] ?? 'no answer', $clients);
        $elapsed = (hrtime(true) - $started) / 1e9;
        echo str_pad($mode, 15), implode(' | ', array_unique($values)), $elapsed < 0.75 ? '' : " SERIALIZED ($elapsed s)", "\n";
    }

    // the child is intact
    echo 'alive: ', $tester->request(query: "mode=usleep")->getBody(), "\n";
    $tester->terminate();
    $tester->expectLogTerminatingNotices();
    $tester->close();
}

proc_terminate($server);
proc_close($server);
unlink($lock);

?>
Done
--EXPECT--
== concurrency 4, threads 1
usleep         ok
nanosleep      ok
select         select 0
socket-timeout read false
flock          flock true
dns            127.0.0.1
curl           curl slow-ok
curl-multi     curl-multi slow-ok
http           http slow-ok
fsockopen      fsockopen slow-ok
file           file read
exec           exec child
proc_open      proc_open proc
popen          popen popen
alive: {"value":"ok"}
== concurrency 2, threads 2
usleep         ok
nanosleep      ok
select         select 0
socket-timeout read false
flock          flock true
dns            127.0.0.1
curl           curl slow-ok
curl-multi     curl-multi slow-ok
http           http slow-ok
fsockopen      fsockopen slow-ok
file           file read
exec           exec child
proc_open      proc_open proc
popen          popen popen
alive: {"value":"ok"}
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-thread-io.worker.src.php');
?>
