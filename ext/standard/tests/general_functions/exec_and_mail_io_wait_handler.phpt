--TEST--
exec(), shell_exec(), system(), passthru(), popen() and mail() with an IO wait handler (posix_spawn and the popen() fallback)
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Linux') die('skip needs /proc and sh');
if (!function_exists('zend_test_io_wait_handler')) die('skip needs the IO wait handler of zend_test');
?>
--INI--
sendmail_path="sleep 1; cat > {TMP}/exec_and_mail_io_wait_handler.out"
--FILE--
<?php

/* The commands are started with posix_spawn() when the system has
 * posix_spawn_file_actions_addchdir(), with popen() otherwise (build with
 * CFLAGS=-DPHP_EXEC_NO_SPAWN to see that path here): the results are the same, and
 * neither holds a helper thread while sendmail does not read. */
function threads(): int
{
    return count(scandir('/proc/self/task')) - 2;
}

zend_test_io_wait_handler(10);

var_dump(exec('echo one; echo two', $lines, $rc), $lines, $rc);
exec('exit 3', $lines, $rc);
var_dump($rc);
var_dump(shell_exec('echo shell'));
var_dump(system('echo sys; exit 5', $rc), $rc);
passthru('echo pass; exit 4', $rc);
var_dump($rc);
$p = popen('echo pipe; exit 2', 'r');
var_dump(fgets($p), pclose($p));
var_dump(exec('cd /; pwd'));
var_dump(@exec('exit 0') === '');

$dir = sys_get_temp_dir();
$out = $dir . '/exec_and_mail_io_wait_handler.out';
$seen = $dir . '/exec_and_mail_io_wait_handler.seen';
@unlink($out);
@unlink($seen);

/* sendmail (see --INI--) starts reading after a second; the message is larger than a
 * pipe holds */
$message = str_repeat("line of the message\n", 60000);
$before = threads();
$observer = proc_open(['sh', '-c', 'sleep 0.4; ls /proc/' . getmypid() . '/task | wc -l > "$0"', $seen], [], $p1);
$start = microtime(true);
var_dump(mail('to@example.com', 'subject', $message));
$took = microtime(true) - $start;
proc_close($observer);
echo "mail() waited for sendmail: ", $took > 0.7 ? 'yes' : "no ($took)", "\n";
$sent = file_get_contents($out);
echo "the message arrived: ", str_contains($sent, "To: to@example.com") && str_ends_with($sent, $message . "\r\n") ? 'yes' : 'no', "\n";
echo "threads while mail() waited: ", (int) file_get_contents($seen) - $before, " more\n";

zend_test_io_wait_handler(null);
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/exec_and_mail_io_wait_handler.out');
@unlink(sys_get_temp_dir() . '/exec_and_mail_io_wait_handler.seen');
?>
--EXPECT--
string(3) "two"
array(2) {
  [0]=>
  string(3) "one"
  [1]=>
  string(3) "two"
}
int(0)
int(3)
string(6) "shell
"
sys
string(3) "sys"
int(5)
pass
int(4)
string(5) "pipe
"
int(2)
string(1) "/"
bool(true)
bool(true)
mail() waited for sendmail: yes
the message arrived: yes
threads while mail() waited: 0 more
