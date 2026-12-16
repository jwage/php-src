--TEST--
FPM: worker mode - a request that registers a user session save handler keeps it across waits and slot reuse, without ini_set() errors
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('session')) die("skip Linux with session"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-session-handler.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
// wraps the default handler, as frameworks do
class Handler extends SessionHandler
{
    public function open(string $path, string $name): bool { return parent::open($path, $name); }
    public function read(string $id): string|false { return parent::read($id); }
    public function write(string $id, string $data): bool { return parent::write($id, $data); }
}
while (php_worker_handle_request(function () {
    set_error_handler(function ($no, $message) { throw new ErrorException($message); });
    try {
        // what a framework does for each request
        session_set_save_handler(new Handler(), true);
        session_start(['save_path' => sys_get_temp_dir()]);
        usleep(100000);
        $_SESSION['n'] = 1;
        session_write_close();
        echo 'ok ', $_GET['a'];
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage();
    }
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 8
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

// more requests than slots: slots are reused after the first ones end
$requests = [];
for ($i = 0; $i < 40; $i++) {
    $requests[] = ['query' => "a=$i"];
}
$responses = $tester->multiRequest($requests, readTimeout: 20000);
$ok = 0;
foreach ($responses as $i => $response) {
    if (trim($response->getBody()) === "ok $i") {
        $ok++;
    } else {
        echo $response->getBody(), "\n";
    }
}
echo "ok $ok of 40\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
ok 40 of 40
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-session-handler.worker.src.php');
?>
