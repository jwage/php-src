--TEST--
mail() with an IO provider: a cancelled write fails at once with the exception pending, and sendmail is handed to the reaper
--EXTENSIONS--
zend_test
posix
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--INI--
sendmail_path="echo $$ > {TMP}/mail_io_provider_cancel.pid; sleep 0.3; cat > /dev/null"
--FILE--
<?php

$pidfile = sys_get_temp_dir() . '/mail_io_provider_cancel.pid';
$message = str_repeat("line of the message\n", 60000);

foreach (['poll' => 'write wait', 'waitpid' => 'sendmail wait'] as $op => $what) {
    @unlink($pidfile);
    zend_test_io_provider_install();
    zend_test_io_provider_answer($op, 'throw');
    try {
        // no warning is raised: the exception is the report
        var_dump(mail('to@example.com', 'subject', $message));
        echo "$what: not cancelled\n";
    } catch (Exception $e) {
        echo "$what: ", $e->getMessage(), "\n";
    }
    $calls = zend_test_io_provider_stats()['calls'];
    zend_test_io_provider_uninstall();
    // cancelled at the first operation, not retried or got around
    var_dump($calls[$op]);
    if ($op === 'poll') {
        var_dump($calls['waitpid']);
    }
    // sendmail writes its pid when its shell has started
    for ($i = 0; $i < 200 && !(int) @file_get_contents($pidfile); $i++) {
        usleep(10000);
    }
    $pid = (int) file_get_contents($pidfile);

    usleep(1500000);
    // sendmail has exited and nobody has waited for it yet
    var_dump(posix_kill($pid, 0));
    proc_close(proc_open(['true'], [], $pipes));
    var_dump(posix_kill($pid, 0));
}
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/mail_io_provider_cancel.pid');
?>
--EXPECT--
write wait: zend_test IO provider cancelled the operation
int(1)
int(0)
bool(true)
bool(false)
sendmail wait: zend_test IO provider cancelled the operation
int(1)
bool(true)
bool(false)
