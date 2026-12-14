--TEST--
FPM: worker mode - mail() waits for sendmail without holding up the other requests
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
?>
--FILE--
<?php

require_once "worker-io.inc";

$script = __DIR__ . '/worker-io-mail.sendmail.sh';

// sendmail that takes 2s to deliver, after reading the message
file_put_contents($script, "#!/bin/sh\ncat > \"\$0.out\"\nsleep 2\nexit 0\n");
chmod($script, 0755);
$r = worker_io_overlap('echo mail("a@example.com", "subject", "body") ? "sent" : "failed";', '', "php_admin_value[sendmail_path] = $script\n");
echo 'slow to deliver: ', $r['slow'], ', other request served meanwhile: ', worker_io_served_meanwhile($r), "\n";
echo 'message reached sendmail: ', str_contains(file_get_contents("$script.out"), "Subject: subject") ? 'yes' : 'no', "\n";

// sendmail that does not read at first: the message (larger than a pipe) cannot be written
file_put_contents($script, "#!/bin/sh\nsleep 2\ncat > \"\$0.out\"\nexit 0\n");
$r = worker_io_overlap('echo mail("a@example.com", "subject", str_repeat("x", 1000000)) ? "sent" : "failed";', '', "php_admin_value[sendmail_path] = $script\n");
echo 'slow to read: ', $r['slow'], ', other request served meanwhile: ', worker_io_served_meanwhile($r), "\n";
echo 'whole message reached sendmail: ', filesize("$script.out") > 1000000 ? 'yes' : 'no', "\n";

// sendmail that fails
file_put_contents($script, "#!/bin/sh\ncat > /dev/null\nsleep 1\nexit 1\n");
$r = worker_io_overlap('echo mail("a@example.com", "subject", "body") ? "sent" : "failed";', '', "php_admin_value[sendmail_path] = $script\n");
echo 'failing sendmail: ', strip_tags(preg_replace('/\s+/', ' ', $r['slow'])), "\n";

?>
Done
--EXPECTF--
slow to deliver: sent, other request served meanwhile: yes
message reached sendmail: yes
slow to read: sent, other request served meanwhile: yes
whole message reached sendmail: yes
failing sendmail: %sWarning: mail(): Sendmail exited with non-zero exit code 1 in %s on line %d failed
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-mail.sendmail.sh');
@unlink(__DIR__ . '/worker-io-mail.sendmail.sh.out');
?>
