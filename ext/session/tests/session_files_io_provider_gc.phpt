--TEST--
The files session handler walks the save path for GC on a helper thread when the request can yield
--EXTENSIONS--
session
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no IO hooks harness on Windows");
?>
--INI--
session.save_handler=files
session.gc_probability=0
session.use_cookies=0
session.cache_limiter=
session.gc_maxlifetime=1000
--FILE--
<?php
ob_start();
$dir = __DIR__ . '/session_files_io_provider_gc';
@mkdir($dir);

function populate(string $dir): void {
    foreach (glob("$dir/sess_*") as $f) {
        unlink($f);
    }
    for ($i = 0; $i < 20; $i++) {
        touch("$dir/sess_old$i", time() - 5000);
    }
    touch("$dir/sess_new", time());
    touch("$dir/other_old", time() - 5000);
}

function gc(string $dir, string $label, bool $details = true): void {
    populate($dir);
    session_save_path($dir);
    session_start();
    $own = 'sess_' . session_id();
    $before = zend_test_ioa_stats()['polls'];
    $n = @session_gc();
    if ($details) {
        var_dump($n);
    }
    echo "$label: ", zend_test_ioa_stats()['polls'] > $before ? "helper thread" : "caller", "\n";
    session_write_close();
    @unlink("$dir/$own");
    if ($details) {
        $left = array_map('basename', glob("$dir/*"));
        sort($left);
        echo implode(',', $left), "\n";
    }
}

echo "-- no provider\n";
gc($dir, 'walk');

echo "-- a provider that can yield\n";
zend_test_ioa_provider_install();
gc($dir, 'walk');

echo "-- a provider that cannot yield\n";
zend_test_ioa_set_yield(false);
gc($dir, 'walk');
zend_test_ioa_set_yield(true);

echo "-- a relative path is walked by the caller, as before (what it finds depends on ZTS)\n";
chdir(__DIR__);
gc('session_files_io_provider_gc', 'walk', false);

echo "-- a directory that cannot be opened is reported, with and without a helper thread\n";
foreach ([false, true] as $yield) {
    zend_test_ioa_set_yield($yield);
    $gone = "$dir/gone";
    @mkdir($gone);
    session_save_path($gone);
    session_start();
    $id = session_id();
    session_write_close();
    session_id($id);
    session_start();
    unlink("$gone/sess_$id");
    rmdir($gone);
    var_dump(session_gc());
    session_abort();
}
echo "done\n";
zend_test_ioa_provider_uninstall();
?>
--CLEAN--
<?php
$dir = __DIR__ . '/session_files_io_provider_gc';
foreach (glob("$dir/*") as $f) {
    unlink($f);
}
@rmdir($dir);
?>
--EXPECTF--
-- no provider
int(20)
walk: caller
other_old,sess_new
-- a provider that can yield
int(20)
walk: helper thread
other_old,sess_new
-- a provider that cannot yield
int(20)
walk: caller
other_old,sess_new
-- a relative path is walked by the caller, as before (what it finds depends on ZTS)
walk: caller
-- a directory that cannot be opened is reported, with and without a helper thread

Notice: session_gc(): ps_files_cleanup_dir: opendir(%sgone) failed: No such file or directory (2) in %s on line %d
bool(false)

Notice: session_gc(): ps_files_cleanup_dir: opendir(%sgone) failed: No such file or directory (2) in %s on line %d
bool(false)
done
