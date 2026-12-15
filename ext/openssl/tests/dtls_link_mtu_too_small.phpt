--TEST--
DTLS: a dtls_link_mtu OpenSSL cannot use is reported
--EXTENSIONS--
openssl
--SKIPIF--
<?php require __DIR__ . '/dtls_skipif.inc'; ?>
--FILE--
<?php
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
$ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'dtls_link_mtu' => 100]]);
var_dump(stream_socket_client('dtls://' . stream_socket_get_name($udp, false), $errno, $errstr, 1,
    STREAM_CLIENT_CONNECT, $ctx));

$ctx = stream_context_create(['ssl' => ['local_cert' => __DIR__ . '/dtls_link_mtu_too_small.pem.tmp', 'dtls_link_mtu' => 100]]);
include 'CertificateGenerator.inc';
(new CertificateGenerator())->saveNewCertAsFileWithKey('mtu', __DIR__ . '/dtls_link_mtu_too_small.pem.tmp');
var_dump(stream_socket_server('dtls://127.0.0.1:0', $errno, $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx));
?>
--CLEAN--
<?php
@unlink(__DIR__ . '/dtls_link_mtu_too_small.pem.tmp');
?>
--EXPECTF--
Warning: stream_socket_client(): The dtls_link_mtu of 100 is below the minimum OpenSSL accepts in %s on line %d

Warning: stream_socket_client(): Failed to enable crypto in %s on line %d

Warning: stream_socket_client(): Unable to connect to dtls://127.0.0.1:%d (%s) in %s on line %d
bool(false)

Warning: stream_socket_server(): The dtls_link_mtu of 100 is below the minimum OpenSSL accepts in %s on line %d

Warning: stream_socket_server(): Unable to connect to dtls://127.0.0.1:%d (%s) in %s on line %d
bool(false)
