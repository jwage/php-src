--TEST--
curl_exec() and curl_multi_select() wait through Any operations with a provider, and are unchanged without one
--EXTENSIONS--
curl
zend_test
--SKIPIF--
<?php
if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks');
if (PHP_OS_FAMILY === 'Windows') die('skip no IO hooks provider on Windows');
?>
--FILE--
<?php
// A small HTTP/1.1 server (a child process) that answers after 200ms
$code = <<<'CODE'
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
while ($client = stream_socket_accept($server, 30)) {
    $request = fread($client, 8192);
    usleep(200000);
    $body = 'slow answer';
    fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
    fclose($client);
}
CODE;
$process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w']], $pipes);
$address = trim(fgets($pipes[1]));

function any_ops(): int { return zend_test_io_provider_active() ? zend_test_io_provider_stats()['calls']['any'] : 0; }

function fetch(string $address): array {
    $ch = curl_init("http://$address/");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $start = hrtime(true);
    $body = curl_exec($ch);
    return [$body, curl_errno($ch), (hrtime(true) - $start) / 1e6 >= 190];
}

function multi_fetch(string $address): array {
    $ch = curl_init("http://$address/");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $running = 0;
    do {
        curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 5);
        }
    } while ($running);
    return [curl_multi_getcontent($ch), curl_multi_info_read($mh)['result']];
}

echo "No provider\n";
var_dump(fetch($address));
var_dump(multi_fetch($address));
var_dump(any_ops());

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
var_dump(fetch($address));
var_dump(any_ops() >= 1);
$before = any_ops();
var_dump(multi_fetch($address));
var_dump(any_ops() > $before);
zend_test_io_provider_uninstall();

echo "Uninstalled\n";
var_dump(fetch($address));

proc_terminate($process);
proc_close($process);
?>
--EXPECT--
No provider
array(3) {
  [0]=>
  string(11) "slow answer"
  [1]=>
  int(0)
  [2]=>
  bool(true)
}
array(2) {
  [0]=>
  string(11) "slow answer"
  [1]=>
  int(0)
}
int(0)
A provider that leaves the wait to the core
array(3) {
  [0]=>
  string(11) "slow answer"
  [1]=>
  int(0)
  [2]=>
  bool(true)
}
bool(true)
array(2) {
  [0]=>
  string(11) "slow answer"
  [1]=>
  int(0)
}
bool(true)
Uninstalled
array(3) {
  [0]=>
  string(11) "slow answer"
  [1]=>
  int(0)
  [2]=>
  bool(true)
}
