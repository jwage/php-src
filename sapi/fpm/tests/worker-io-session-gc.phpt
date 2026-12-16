--TEST--
FPM: worker mode - the garbage collection of the session files lets the other requests run
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session");
if (!worker_io_shim(sys_get_temp_dir())) die("skip no C compiler for the slow file system shim (not in a sanitizer build)");
?>
--FILE--
<?php

require_once "worker-io.inc";

// 30 expired session files whose deletion takes 100ms each, as on a file system that is not local
$dir = __DIR__ . '/worker-io-session-gc.dir';
@mkdir($dir);
for ($i = 0; $i < 30; $i++) {
    touch("$dir/sess_slow$i", time() - 1000);
}
putenv('LD_PRELOAD=' . worker_io_shim(__DIR__));
putenv('IOSHIM_MS=100');

$r = worker_io_overlap(
    'session_start(); echo "started";',
    '',
    "php_admin_value[session.save_path] = $dir\n"
    . "php_admin_value[session.gc_probability] = 1\n"
    . "php_admin_value[session.gc_divisor] = 1\n"
    . "php_admin_value[session.gc_maxlifetime] = 60\n"
    . "php_admin_value[session.use_cookies] = 0\n"
    . "php_admin_value[session.cache_limiter] =\n"
);
putenv('LD_PRELOAD');

echo 'result: ', $r['slow'], "\n";
echo 'other request served meanwhile: ', worker_io_served_meanwhile($r, 1.0), "\n";
echo 'expired files removed: ', count(glob("$dir/sess_slow*")) === 0 ? 'yes' : 'no', "\n";

?>
Done
--EXPECT--
result: started
other request served meanwhile: yes
expired files removed: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-io-shim.c');
@unlink(__DIR__ . '/worker-io-shim.so');
foreach (glob(__DIR__ . '/worker-io-session-gc.dir/*') as $f) {
    unlink($f);
}
@rmdir(__DIR__ . '/worker-io-session-gc.dir');
?>
