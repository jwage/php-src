--TEST--
mail() with an IO provider that cannot wait for the pipe: the whole message is still written, with no spinning
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--INI--
sendmail_path="sleep 0.2; cat > {TMP}/mail_io_provider_wait_fails.out"
--FILE--
<?php

$out = sys_get_temp_dir() . '/mail_io_provider_wait_fails.out';
@unlink($out);

// sendmail reads only after 0.2s, so the pipe is full when the wait for it is made
$message = str_repeat("line of the message\n", 60000);
foreach (['timeout', 'cancelled'] as $answer) {
    @unlink($out);
    zend_test_io_provider_install();
    // the wait fails without anything cancelling the caller (no exception pending)
    zend_test_io_provider_answer('poll', $answer);
    var_dump(mail('to@example.com', 'subject', $message));
    $calls = zend_test_io_provider_stats()['calls']['poll'];
    zend_test_io_provider_uninstall();
    var_dump(str_ends_with(file_get_contents($out), $message . "\r\n"));
    // the wait was made, and was not repeated in a loop that does not end
    var_dump($calls > 0 && $calls < 100);
}
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/mail_io_provider_wait_fails.out');
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
