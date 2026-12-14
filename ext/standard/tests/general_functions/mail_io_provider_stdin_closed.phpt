--TEST--
mail() with an IO provider when the process has no standard input: sendmail still gets the message on its stdin
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO provider on Windows");
?>
--INI--
sendmail_path="cat > {TMP}/mail_io_provider_stdin_closed.out"
--FILE--
<?php

$out = sys_get_temp_dir() . '/mail_io_provider_stdin_closed.out';
@unlink($out);

zend_test_io_provider_install();

// descriptor 0 is free: the pipe to sendmail would get it, and it is the very descriptor
// that sendmail is to have as its stdin (the pipe is moved above descriptor 2)
fclose(STDIN);

var_dump(mail('to@example.com', 'subject', "the message\n"));
echo str_contains(file_get_contents($out), "the message\n") ? "delivered\n" : "lost\n";

// and the output of a command, with descriptor 1 free
var_dump(shell_exec('echo output'));

zend_test_io_provider_uninstall();
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/mail_io_provider_stdin_closed.out');
?>
--EXPECT--
bool(true)
delivered
string(7) "output
"
