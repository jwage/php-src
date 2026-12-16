--TEST--
FPM: worker mode - a reverse lookup (gethostbyaddr) lets the other requests run
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
if (!worker_io_shim(sys_get_temp_dir())) die("skip no C compiler for the slow resolver shim (not in a sanitizer build)");
?>
--FILE--
<?php

require_once "worker-io.inc";

putenv('LD_PRELOAD=' . worker_io_shim(__DIR__));
putenv('IOSHIM_MS=2000');

$r = worker_io_overlap('echo gethostbyaddr("192.0.2.77");');
putenv('LD_PRELOAD');

echo 'answer: ', $r['slow'], "\n";
echo 'quick request served meanwhile: ', worker_io_served_meanwhile($r), "\n";

?>
Done
--EXPECT--
answer: 192.0.2.77
quick request served meanwhile: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-shim.c');
@unlink(__DIR__ . '/worker-io-shim.so');
?>
