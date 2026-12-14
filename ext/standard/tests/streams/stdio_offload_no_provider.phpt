--TEST--
Without a provider, or with one that cannot yield, plain file and device I/O stays on the calling thread
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
if (!is_writable(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null')) die("skip the character device is not writable");
?>
--FILE--
<?php
$dir = __DIR__ . '/stdio_offload_no_provider';
@mkdir($dir);
$file = "$dir/data.txt";
file_put_contents($file, str_repeat('abc', 1000));

function exercise(string $file): void {
    $f = fopen($file, 'r');
    var_dump(strlen(fread($f, 4000)), feof($f));
    var_dump(fread($f, 4000));
    fclose($f);
    $d = fopen(PHP_OS_FAMILY === 'Linux' ? '/dev/urandom' : '/dev/null', 'w');
    stream_set_write_buffer($d, 0);
    var_dump(fwrite($d, 'xyz'));
    fclose($d);
}

echo "-- no provider\n";
exercise($file);

echo "-- a provider that cannot yield: no wait for a helper thread\n";
zend_test_ioa_provider_install(['yield' => false]);
exercise($file);
var_dump(zend_test_ioa_stats());
zend_test_ioa_provider_uninstall();

echo "-- a provider that can: the device write waits for its helper thread\n";
zend_test_ioa_provider_install();
exercise($file);
var_dump(zend_test_ioa_stats()['polls'] > 0);
zend_test_ioa_provider_uninstall();
?>
--CLEAN--
<?php
$dir = __DIR__ . '/stdio_offload_no_provider';
@unlink("$dir/data.txt");
@rmdir($dir);
?>
--EXPECT--
-- no provider
int(3000)
bool(true)
string(0) ""
int(3)
-- a provider that cannot yield: no wait for a helper thread
int(3000)
bool(true)
string(0) ""
int(3)
array(2) {
  ["polls"]=>
  int(0)
  ["timers"]=>
  int(0)
}
-- a provider that can: the device write waits for its helper thread
int(3000)
bool(true)
string(0) ""
int(3)
bool(true)
