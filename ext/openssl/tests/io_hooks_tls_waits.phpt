--TEST--
TLS handshake and data waits go through the IO provider and a cancelled wait ends the call
--EXTENSIONS--
openssl
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (!function_exists("proc_open")) die("skip no proc_open");
?>
--FILE--
<?php
$certFile = __DIR__ . DIRECTORY_SEPARATOR . 'io_hooks_tls_waits.pem.tmp';
$cacertFile = __DIR__ . DIRECTORY_SEPARATOR . 'io_hooks_tls_waits-ca.pem.tmp';

$serverCode = <<<'CODE'
    $serverUri = "ssl://127.0.0.1:0";
    $serverFlags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN;
    $serverCtx = stream_context_create(['ssl' => [
        'local_cert' => '%s',
    ]]);

    $server = stream_socket_server($serverUri, $errno, $errstr, $serverFlags, $serverCtx);
    phpt_notify_server_start($server);

    $conn = stream_socket_accept($server, 5);
    fread($conn, 4);
    usleep(500000);
    fwrite($conn, 'pong');
    usleep(500000);
CODE;
$serverCode = sprintf($serverCode, $certFile);

$clientCode = <<<'CODE'
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'cafile' => '%s',
        'peer_name' => 'io_hooks_tls_waits',
    ]]);

    zend_test_io_provider_install();
    $client = stream_socket_client("ssl://{{ ADDR }}", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
    var_dump(is_resource($client));

    // a read that has to wait: Poll operations, and the data arrives
    zend_test_io_provider_reset();
    fwrite($client, 'ping');
    stream_set_timeout($client, 5);
    $t = microtime(true);
    var_dump(fread($client, 4), microtime(true) - $t >= 0.3);
    var_dump(zend_test_io_provider_stats()['calls']['poll'] >= 1);

    // the provider wakes up without readiness: the read waits on and times out when it should
    zend_test_io_provider_reset();
    zend_test_io_provider_answer('poll', 'ready');
    stream_set_timeout($client, 0, 300000);
    $t = microtime(true);
    var_dump(fread($client, 4));
    var_dump(microtime(true) - $t >= 0.25, stream_get_meta_data($client)['timed_out']);
    zend_test_io_provider_answer('poll', 'unsupported');

    // cancelled in the read
    zend_test_io_provider_answer('poll', 'throw');
    stream_set_timeout($client, 5);
    try {
        fread($client, 4);
        echo "not reached\n";
    } catch (Exception $e) {
        echo $e->getMessage(), "\n";
    }

    // cancelled in the handshake: nobody answers the ClientHello
    zend_test_io_provider_answer('poll', 'unsupported');
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $a = stream_socket_client('tcp://' . stream_socket_get_name($silent, false));
    zend_test_io_provider_reset();
    zend_test_io_provider_answer('poll', 'throw');
    try {
        stream_socket_enable_crypto($a, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        echo "not reached\n";
    } catch (Exception $e) {
        echo $e->getMessage(), "\n";
    }
    var_dump(zend_test_io_provider_stats()['calls']['poll']);
    zend_test_io_provider_uninstall();
CODE;
$clientCode = sprintf($clientCode, $cacertFile);

include 'CertificateGenerator.inc';
$certificateGenerator = new CertificateGenerator();
$certificateGenerator->saveCaCert($cacertFile);
$certificateGenerator->saveNewCertAsFileWithKey('io_hooks_tls_waits', $certFile);

include 'ServerClientTestCase.inc';
ServerClientTestCase::getInstance()->run($clientCode, $serverCode);
?>
--CLEAN--
<?php
@unlink(__DIR__ . DIRECTORY_SEPARATOR . 'io_hooks_tls_waits.pem.tmp');
@unlink(__DIR__ . DIRECTORY_SEPARATOR . 'io_hooks_tls_waits-ca.pem.tmp');
?>
--EXPECT--
bool(true)
string(4) "pong"
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
zend_test IO provider cancelled the operation
zend_test IO provider cancelled the operation
int(1)
