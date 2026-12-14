--TEST--
exec family with an IO provider: a wait for the command that is cancelled hands the child to the reaper, which collects it once it has exited
--EXTENSIONS--
zend_test
posix
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--FILE--
<?php

$pidfile = sys_get_temp_dir() . '/exec_io_provider_cancel.pid';
$cmd = 'echo $$ > ' . escapeshellarg($pidfile) . '; exec >&-; sleep 0.3';

foreach (['shell_exec', 'exec', 'system', 'passthru'] as $function) {
    @unlink($pidfile);
    zend_test_io_provider_install();
    // the provider cancels the wait the way a scheduler does for a request that is torn down
    zend_test_io_provider_answer('waitpid', 'throw');
    try {
        $function($cmd);
        echo "$function: not cancelled\n";
    } catch (Exception $e) {
        echo "$function: ", $e->getMessage(), "\n";
    }
    zend_test_io_provider_uninstall();
    $pid = (int) file_get_contents($pidfile);

    // the command runs on, and nobody waits for it
    var_dump(posix_kill($pid, 0));
    usleep(500000);
    // it has exited and is not reaped yet: a zombie, which a signal 0 still reaches
    var_dump(posix_kill($pid, 0));
    // the next wait of the process reaps it
    proc_close(proc_open(['true'], [], $pipes));
    var_dump(posix_kill($pid, 0));
}
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/exec_io_provider_cancel.pid');
?>
--EXPECT--
shell_exec: zend_test IO provider cancelled the operation
bool(true)
bool(true)
bool(false)
exec: zend_test IO provider cancelled the operation
bool(true)
bool(true)
bool(false)
system: zend_test IO provider cancelled the operation
bool(true)
bool(true)
bool(false)
passthru: zend_test IO provider cancelled the operation
bool(true)
bool(true)
bool(false)
