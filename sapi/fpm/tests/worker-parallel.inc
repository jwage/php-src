<?php

/* helpers of the worker-parallel-* tests: ext-parallel (krakjoe/parallel, third
 * party, ZTS only) inside the async worker mode. The extension is not bundled:
 * build it as a shared extension against the tree under test and point
 * TEST_FPM_EXTENSION_DIR at the directory that holds parallel.so. */

require_once "worker-threads.inc";

function parallel_skip_unless_loadable(): void
{
    threads_skip_unless_zts();
    $dir = getenv('TEST_FPM_EXTENSION_DIR');
    if (!$dir || !file_exists("$dir/parallel.so")) {
        die("skip needs ext-parallel: TEST_FPM_EXTENSION_DIR must hold parallel.so");
    }
}

/* The worker script: $body is the code of the handler, it runs inside
 * php_worker_handle_request(). `parallel_wait($future)` is the yielding wait. */
function parallel_script(string $name, string $body, string $boot = ''): string
{
    $script = __DIR__ . "/$name.worker.src.php";
    file_put_contents($script, <<<PHP
<?php
use parallel\\Runtime;
use parallel\\Future;
use parallel\\Channel;
use parallel\\Events;
use parallel\\Sync;

/* the yielding wait: other requests of the thread run between the polls */
function parallel_wait(Future \$future, int \$pause = 1000)
{
    while (!\$future->done()) {
        usleep(\$pause);
    }
    return \$future->value();
}

$boot

while (php_worker_handle_request(function () {
    $body
})) {
}
PHP);

    return $script;
}

/* A pool config; $extra are more worker.* lines. */
function parallel_config(string $script, int $concurrency, int $threads, string $extra = ''): string
{
    $threads = $threads > 1 ? "worker.threads = $threads" : '';

    return <<<EOT
[global]
error_log = {{FILE:LOG}}
pid = {{FILE:PID}}
process_control_timeout = 10
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = $concurrency
$threads
$extra
EOT;
}

function parallel_start(FPM\Tester $tester): void
{
    $tester->start(extensions: ['parallel']);
    $tester->expectLogStartNotices();
}

/* Sends the queries together; returns the bodies as decoded JSON and the seconds it took. */
function parallel_burst(string $address, array $queries): array
{
    $started = hrtime(true);
    $results = threads_burst($address, $queries);

    return [$results, (hrtime(true) - $started) / 1e9];
}

/* A local HTTP server in a process of its own: answers every connection with
 * "slow-ok" after $ms milliseconds, any number at the same time. Returns
 * [process, port]. */
function parallel_slow_server(int $ms)
{
    $code = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");
$pending = [];
$ms = (int) $argv[1];
for (;;) {
    $read = array_merge([$server], array_column($pending, 'socket'));
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 20000) > 0) {
        foreach ($read as $socket) {
            if ($socket === $server) {
                $client = stream_socket_accept($server);
                $pending[(int) $client] = ['socket' => $client, 'at' => null, 'data' => ''];
            } else {
                $pending[(int) $socket]['data'] .= fread($socket, 8192);
                if (str_contains($pending[(int) $socket]['data'], "\r\n\r\n") && !$pending[(int) $socket]['at']) {
                    $pending[(int) $socket]['at'] = hrtime(true) + $ms * 1000000;
                }
            }
        }
    }
    foreach ($pending as $key => $p) {
        if ($p['at'] && hrtime(true) >= $p['at']) {
            fwrite($p['socket'], "HTTP/1.0 200 OK\r\nContent-Length: 7\r\n\r\nslow-ok");
            fclose($p['socket']);
            unset($pending[$key]);
        }
    }
}
PHP;
    $process = proc_open([PHP_BINARY, '-n', '-r', $code, (string) $ms], [1 => ['pipe', 'w']], $pipes);
    $port = (int) trim(fgets($pipes[1]));

    return [$process, $port];
}
