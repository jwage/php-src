<?php

/* helpers of the worker.threads tests */

require_once "tester.inc";

/* worker.threads needs a ZTS build; every test that runs threads skips otherwise */
function threads_skip_unless_zts(): void
{
    if (!ZEND_THREAD_SAFE) {
        die("skip needs a ZTS build");
    }
    if (PHP_OS_FAMILY !== 'Linux') {
        die("skip Linux");
    }
}

/* Opens a connection and sends one FastCGI request without waiting for the answer. */
function threads_send(string $address, string $query = '', string $script = '/x.php')
{
    $record = fn (int $type, string $body) => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
    $pair = fn (string $name, string $value) => chr(strlen($name)) . chr(strlen($value)) . $name . $value;
    $client = stream_socket_client("tcp://$address");
    $params = $pair('SCRIPT_FILENAME', $script) . $pair('REQUEST_METHOD', 'GET') . $pair('QUERY_STRING', $query)
        . $pair('SERVER_PROTOCOL', 'HTTP/1.1') . $pair('REQUEST_URI', $script . '?' . $query)
        . $pair('SCRIPT_NAME', $script) . $pair('DOCUMENT_URI', $script);
    fwrite($client, $record(1, pack('nCx5', 1, 0)) . $record(4, $params) . $record(4, '') . $record(5, ''));
    stream_set_timeout($client, 20);

    return $client;
}

/* The body of the answer of a connection opened by threads_send(), or '' when there is none. */
function threads_body($client): string
{
    $data = stream_get_contents($client);
    fclose($client);
    $position = strpos($data, "\r\n\r\n");
    $stdout = '';
    // FastCGI records: type 6 is STDOUT
    $offset = 0;
    while ($offset + 8 <= strlen($data)) {
        $header = unpack('Cversion/Ctype/nid/nlength/Cpadding', substr($data, $offset, 8));
        if ($header['type'] === 6) {
            $stdout .= substr($data, $offset + 8, $header['length']);
        }
        $offset += 8 + $header['length'] + $header['padding'];
    }
    $position = strpos($stdout, "\r\n\r\n");

    return $position === false ? '' : substr($stdout, $position + 4);
}

/* Sends the queries at the same time and returns the decoded JSON bodies. */
function threads_burst(string $address, array $queries): array
{
    $clients = [];
    foreach ($queries as $query) {
        $clients[] = threads_send($address, $query);
    }

    return array_map(fn ($client) => json_decode(threads_body($client), true) ?? ['error' => 'no answer'], $clients);
}

/* Starts a burst on every round and returns the answers of all rounds: with a request that waits,
 * each of the threads takes one of the requests of a burst, so after a few rounds every thread served. */
function threads_rounds(string $address, int $threads, int $rounds): array
{
    $answers = [];
    for ($round = 0; $round < $rounds; $round++) {
        $answers = array_merge($answers, threads_burst($address, array_fill(0, $threads, "round=$round")));
    }

    return $answers;
}
