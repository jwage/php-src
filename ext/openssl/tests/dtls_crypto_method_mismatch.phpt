--TEST--
DTLS and TLS crypto methods are refused on the other kind of transport
--EXTENSIONS--
openssl
--SKIPIF--
<?php require __DIR__ . '/dtls_skipif.inc'; ?>
--FILE--
<?php
/* A listening socket that never answers: with the methods taken as given the handshake would run
 * into its timeout, the mismatch has to be reported before anything is sent */
$tcp = stream_socket_server('tcp://127.0.0.1:0');
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);

$client = stream_socket_client('tcp://' . stream_socket_get_name($tcp, false), $errno, $errstr, 1);
stream_context_set_option($client, 'ssl', 'verify_peer', false);
var_dump(stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_DTLS_ANY_CLIENT));

$client = stream_socket_client('udp://' . stream_socket_get_name($udp, false), $errno, $errstr, 1);
stream_context_set_option($client, 'ssl', 'verify_peer', false);
var_dump(stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_CLIENT));

/* The same through the crypto_method option of a context */
$ctx = stream_context_create(['ssl' => ['crypto_method' => STREAM_CRYPTO_METHOD_TLS_CLIENT, 'verify_peer' => false]]);
var_dump(stream_socket_client('dtls://' . stream_socket_get_name($udp, false), $errno, $errstr, 1,
    STREAM_CLIENT_CONNECT, $ctx));

$ctx = stream_context_create(['ssl' => ['crypto_method' => STREAM_CRYPTO_METHOD_DTLS_ANY_CLIENT, 'verify_peer' => false]]);
var_dump(stream_socket_client('tls://' . stream_socket_get_name($tcp, false), $errno, $errstr, 1,
    STREAM_CLIENT_CONNECT, $ctx));

/* ... and for a server */
$ctx = stream_context_create(['ssl' => ['crypto_method' => STREAM_CRYPTO_METHOD_TLS_SERVER, 'local_cert' => __FILE__]]);
var_dump(stream_socket_server('dtls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx));
?>
--EXPECTF--
Warning: stream_socket_enable_crypto(): The crypto method is for a datagram transport (DTLS) and cannot be used on a stream socket in %s on line %d
bool(false)

Warning: stream_socket_enable_crypto(): The crypto method is for a stream transport (TLS) and cannot be used on a datagram socket in %s on line %d
bool(false)

Warning: stream_socket_client(): The crypto method is for a stream transport (TLS) and cannot be used on a datagram socket in %s on line %d

Warning: stream_socket_client(): Failed to enable crypto in %s on line %d

Warning: stream_socket_client(): Unable to connect to dtls://127.0.0.1:%d (%s) in %s on line %d
bool(false)

Warning: stream_socket_client(): The crypto method is for a datagram transport (DTLS) and cannot be used on a stream socket in %s on line %d

Warning: stream_socket_client(): Failed to enable crypto in %s on line %d

Warning: stream_socket_client(): Unable to connect to tls://127.0.0.1:%d (%s) in %s on line %d
bool(false)

Warning: stream_socket_server(): The crypto method is for a stream transport (TLS) and cannot be used on a datagram socket in %s on line %d

Warning: stream_socket_server(): Unable to connect to dtls://127.0.0.1:%d (%s) in %s on line %d
bool(false)
