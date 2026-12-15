--TEST--
A signal handler interrupting a connection attempt does not make the next address be tried
--EXTENSIONS--
pcntl
posix
sockets
--SKIPIF--
<?php
// A connection attempt to a listener whose accept queue is full hangs on Linux, which drops it; other
// systems refuse it at once, so there is nothing for a signal to interrupt
if (PHP_OS_FAMILY !== 'Linux') die("skip a full accept queue hangs a connection attempt on Linux only");
$infos = @socket_addrinfo_lookup('localhost', null, ['ai_socktype' => SOCK_STREAM]);
$families = [];
foreach ($infos ?: [] as $info) {
    $families[socket_addrinfo_explain($info)['ai_family']] = true;
}
if (!isset($families[AF_INET], $families[AF_INET6])) die("skip localhost does not resolve to IPv4 and IPv6");
?>
--FILE--
<?php
// "localhost" resolves to 127.0.0.1 and ::1. Both listeners have a full accept
// queue, so connect() to either of them hangs.
function listen_with_full_backlog(string $address, int $port) {
    $context = stream_context_create(['socket' => ['backlog' => 0]]);
    $server = @stream_socket_server("tcp://$address:$port", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    if (!$server) {
        return [null, null, 0];
    }
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    $clients = [];
    for ($i = 0; $i < 4; $i++) {
        $clients[] = stream_socket_client("tcp://$address:$port", $errno, $errstr, 1, STREAM_CLIENT_ASYNC_CONNECT);
    }
    return [$server, $clients, $port];
}

for ($try = 0; $try < 10; $try++) {
    [$server4, $clients4, $port] = listen_with_full_backlog('127.0.0.1', 0);
    [$server6, $clients6] = listen_with_full_backlog('[::1]', $port);
    if ($server4 && $server6) {
        break;
    }
}
if (!$server4 || !$server6) {
    die("Could not set up the listeners\n");
}
// The backlog is a hint: make sure that the next connection attempt hangs
$probe = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 0.3);
if ($probe) {
    die("Accept queue is not full\n");
}

pcntl_signal(SIGUSR1, function (int $signo) {
    echo "handler\n";
    return Pcntl\SignalReturn::Interrupt;
});

$parent = posix_getpid();
$pid = pcntl_fork();
if ($pid === 0) {
    usleep(300_000);
    posix_kill($parent, SIGUSR1);
    exit(0);
}

$start = hrtime(true);
$client = @stream_socket_client("tcp://localhost:$port", $errno, $errstr, 20);
$elapsed = (hrtime(true) - $start) / 1e9;

var_dump($client);
var_dump($errno === (defined('SOCKET_EINTR') ? SOCKET_EINTR : 4));
// The second address must not have been tried: that would take the whole 20s timeout
var_dump($elapsed < 10);

pcntl_waitpid($pid, $status);
?>
--EXPECT--
handler
bool(false)
bool(true)
bool(true)
