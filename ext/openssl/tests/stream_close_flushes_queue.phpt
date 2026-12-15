--TEST--
TLS close: data a non-blocking write accepted is delivered before the stream closes
--EXTENSIONS--
openssl
--SKIPIF--
<?php
if (!function_exists('proc_open')) die('skip proc_open() not available');
?>
--FILE--
<?php
$certFile = __DIR__ . DIRECTORY_SEPARATOR . 'stream_close_flushes_queue.pem.tmp';
include 'CertificateGenerator.inc';
(new CertificateGenerator())->saveNewCertAsFileWithKey('close-flush', $certFile);

/* The client fills the socket buffers while the server does not read, closes the stream and tells
 * the server how many bytes its writes accepted. All of them must reach the server. */
$serverCode = <<<'CODE'
    ini_set('display_errors', 'stderr');
    $ctx = stream_context_create(['ssl' => ['local_cert' => '%s']]);
    $server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr,
        STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
    phpt_notify_server_start($server);

    $peer = stream_socket_accept($server, 10);
    $sent = (int) phpt_wait();
    stream_set_timeout($peer, 5);

    $received = 0;
    while ($received < $sent && !feof($peer)) {
        $data = fread($peer, 65536);
        if ($data === false || $data === '') {
            if (stream_get_meta_data($peer)['timed_out']) {
                break;
            }
            continue;
        }
        $received += strlen($data);
    }
    phpt_notify(message: $sent === $received ? 'all delivered' : "sent $sent, received $received");
    fclose($peer);
    fclose($server);
CODE;
$serverCode = sprintf($serverCode, $certFile);

$clientCode = <<<'CODE'
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $client = stream_socket_client('tls://{{ ADDR }}', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    stream_set_blocking($client, false);
    /* Take the session tickets of the server, an unread record would reset the connection on close */
    usleep(200000);
    fread($client, 1);

    $chunk = str_repeat('a', 8192);
    $sent = 0;
    $stalled = 0;
    while ($stalled < 5 && $sent < 256 * 1024 * 1024) {
        $written = fwrite($client, $chunk);
        if ($written === false || $written === 0) {
            $stalled++;
            usleep(20000);
            continue;
        }
        $stalled = 0;
        $sent += $written;
    }
    /* The server reads from now on; the close must still deliver what the writes accepted */
    phpt_notify(message: (string) $sent);
    fclose($client);
    echo phpt_wait();
CODE;

include 'ServerClientTestCase.inc';
ServerClientTestCase::getInstance()->run($clientCode, $serverCode);
?>
--CLEAN--
<?php
@unlink(__DIR__ . DIRECTORY_SEPARATOR . 'stream_close_flushes_queue.pem.tmp');
?>
--EXPECT--
all delivered
