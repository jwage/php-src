--TEST--
exec(), shell_exec(), system() and passthru() with an IO provider: the command is waited for with a WaitPid operation, the results are the same
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--FILE--
<?php

function run(): array {
    $out = [];
    $out[] = exec('echo one; echo two', $lines, $rc);
    $out[] = $lines;
    $out[] = $rc;
    exec('exit 3', $lines, $rc);
    $out[] = $rc;
    $out[] = shell_exec('echo shell');
    ob_start();
    $out[] = system('echo sys; exit 5', $rc);
    $out[] = $rc;
    passthru('echo pass; exit 4', $rc);
    $out[] = $rc;
    $out[] = ob_get_clean();
    $out[] = exec('cd /; pwd');
    $out[] = shell_exec('exit 0') === null || shell_exec('exit 0') === '';
    $out[] = @exec('kill -9 $$', $lines, $rc);
    $out[] = $rc;
    return $out;
}

// no provider: popen() as ever
$plain = run();
var_dump($plain[0], $plain[2], $plain[3]);

var_dump(zend_test_io_provider_install());
$with = run();
$stats = zend_test_io_provider_stats();
// at least one operation for each of the 8 commands (where a process cannot be waited for through a
// descriptor, one command takes several: the wait is repeated)
var_dump($stats['calls']['waitpid'] >= 8);
var_dump($stats['last']['waitpid']['infinite'], $stats['last']['waitpid']['nonblocking'], $stats['last']['waitpid']['handle']);
var_dump(zend_test_io_provider_uninstall());

echo "same results: ", $plain === $with ? "yes" : "no", "\n";
if ($plain !== $with) {
    var_dump($plain, $with);
}

// the command is started from the current directory of the script
var_dump(zend_test_io_provider_install());
chdir(sys_get_temp_dir());
var_dump(realpath(exec('pwd')) === realpath(sys_get_temp_dir()));
var_dump(zend_test_io_provider_uninstall());
?>
--EXPECT--
string(3) "two"
int(0)
int(3)
bool(true)
bool(true)
bool(true)
bool(false)
bool(false)
bool(true)
same results: yes
bool(true)
bool(true)
bool(true)
