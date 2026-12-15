--TEST--
TLS write timeout: data a timed out write reported as not written is not sent twice
--EXTENSIONS--
openssl
--SKIPIF--
<?php
if (!function_exists('proc_open')) die('skip proc_open() not available');
// it builds and checks 24 MB one 32-bit counter at a time: too slow for the time the tests are given
if (getenv('SKIP_ASAN') || getenv('SKIP_MSAN')) die('skip too slow in a sanitizer build');
?>
--FILE--
<?php
$certFile = __DIR__ . DIRECTORY_SEPARATOR . 'stream_write_timeout_retry.pem.tmp';
include 'CertificateGenerator.inc';
(new CertificateGenerator())->saveNewCertAsFileWithKey('write-timeout', $certFile);

/* The client sends a sequence of 32-bit counters and retries what a write did not take, the way
 * fwrite() callers do after a timeout. The server does not read until the client has run into its
 * timeout, then checks that it receives every counter exactly once. */
$serverCode = <<<'CODE'
    ini_set('display_errors', 'stderr');
    $ctx = stream_context_create(['ssl' => ['local_cert' => '%s']]);
    $server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
    phpt_notify_server_start($server);

    $peer = stream_socket_accept($server, 10);
    phpt_wait();
    stream_set_timeout($peer, 10);

    $expected = 0;
    $received = 0;
    $tail = '';
    $bad = null;
    while ($received < 24 * 1024 * 1024 && !feof($peer)) {
        $data = fread($peer, 65536);
        if ($data === false || $data === '') {
            if (stream_get_meta_data($peer)['timed_out']) {
                break;
            }
            continue;
        }
        $received += strlen($data);
        $data = $tail . $data;
        $usable = strlen($data) & ~3;
        for ($i = 0; $i < $usable; $i += 4) {
            if (unpack('N', $data, $i)[1] !== $expected++) {
                $bad = $expected - 1;
                break 2;
            }
        }
        $tail = substr($data, $usable);
    }
    phpt_notify(message: json_encode([$bad, $received]));
    fclose($peer);
    fclose($server);
CODE;
$serverCode = sprintf($serverCode, $certFile);

$clientCode = <<<'CODE'
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $client = stream_socket_client('tls://{{ ADDR }}', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    stream_set_timeout($client, 0, 300000);

    $total = 24 * 1024 * 1024;
    $payload = '';
    for ($i = 0; $i < $total / 4; $i++) {
        $payload .= pack('N', $i);
    }

    $offset = 0;
    $stalls = 0;
    $notified = false;
    while ($offset < $total) {
        $written = fwrite($client, substr($payload, $offset, 262144));
        if ($written === false || $written === 0) {
            /* A stalled write: let the server read from now on */
            if (!$notified) {
                phpt_notify();
                $notified = true;
            }
            if (++$stalls > 200) {
                break;
            }
            continue;
        }
        $offset += $written;
        if (!$notified && stream_get_meta_data($client)['timed_out']) {
            phpt_notify();
            $notified = true;
        }
    }
    if (!$notified) {
        phpt_notify();
    }
    var_dump($offset === $total);
    /* Stays open until the server has read everything it is going to read */
    echo phpt_wait();
    fclose($client);
CODE;

include 'ServerClientTestCase.inc';
ServerClientTestCase::getInstance()->run($clientCode, $serverCode);
?>
--CLEAN--
<?php
@unlink(__DIR__ . DIRECTORY_SEPARATOR . 'stream_write_timeout_retry.pem.tmp');
?>
--EXPECT--
bool(true)
[null,25165824]
