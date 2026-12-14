--TEST--
mail() with an IO provider: the message is written to sendmail as the pipe takes it, and sendmail is waited for with a WaitPid operation
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--INI--
sendmail_path="sleep 0.3; cat > {TMP}/mail_io_provider.out; exit"
--FILE--
<?php

$out = sys_get_temp_dir() . '/mail_io_provider.out';
// sendmail reads after 0.3s, and the message is larger than a pipe holds
$message = str_repeat("line of the message\n", 60000);

// no provider: popen() as ever
@unlink($out);
var_dump(mail('to@example.com', 'subject', $message));
$plain = file_get_contents($out);
var_dump(str_starts_with($plain, "To: to@example.com\r\nSubject: subject\r\n\r\n"), str_ends_with($plain, $message . "\r\n"));

@unlink($out);
zend_test_io_provider_install();
var_dump(mail('to@example.com', 'subject', $message, "X-Header: 1"));
$stats = zend_test_io_provider_stats();
zend_test_io_provider_uninstall();
$sent = file_get_contents($out);
echo "the message arrived: ", str_starts_with($sent, "To: to@example.com\r\nSubject: subject\r\nX-Header: 1\r\n\r\n") && str_ends_with($sent, $message . "\r\n") ? 'yes' : 'no', "\n";
echo "waited for the pipe: ", $stats['calls']['poll'] > 0 ? 'yes' : 'no', "\n";
echo "waited for sendmail: ", $stats['calls']['waitpid'], "\n";

// the exit status of sendmail is the result (the additional parameters go after the path)
zend_test_io_provider_install();
foreach (['1', '75', '0'] as $code) {
    var_dump(mail('to@example.com', 'subject', 'text', '', $code));
}
zend_test_io_provider_uninstall();
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/mail_io_provider.out');
?>
--EXPECTF--
bool(true)
bool(true)
bool(true)
bool(true)
the message arrived: yes
waited for the pipe: yes
waited for sendmail: 1

Warning: mail(): Sendmail exited with non-zero exit code 1 in %s on line %d
bool(false)
bool(true)
bool(true)
