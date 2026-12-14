--TEST--
FPM: worker mode - autoloaders, mbstring, stream wrappers, default context, cwd, intl and error_get_last() stay with their request while others run
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux");
foreach (['mbstring', 'intl', 'spl'] as $ext) { if (!extension_loaded($ext)) die("skip $ext required"); } ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-state-overlap.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
class Wrapper {}
class Filter extends php_user_filter {}
spl_autoload_register(function ($class) {});
$boot_cwd = getcwd();

function snapshot(): array {
    global $boot_cwd;
    return [
        'loaders' => count(spl_autoload_functions()),
        'extensions' => spl_autoload_extensions(),
        'mb_encoding' => mb_internal_encoding(),
        'mb_substitute' => mb_substitute_character(),
        'wrappers' => array_values(array_filter(stream_get_wrappers(), fn ($w) => $w[0] === 'x')),
        'filters' => array_values(array_filter(stream_get_filters(), fn ($f) => $f[0] === 'x')),
        'user_agent' => stream_context_get_options(stream_context_get_default())['http']['user_agent'] ?? null,
        'cwd' => getcwd() === $boot_cwd ? 'boot' : getcwd(),
        'last_error' => error_get_last()['message'] ?? null,
        'intl_error' => intl_get_error_code() !== 0,
    ];
}

while (php_worker_handle_request(function () {
    $who = $_GET['who'];
    if ($who === 'peek') {
        echo json_encode(snapshot());
        return;
    }
    $start = snapshot();
    if ($who === 'a') {
        $name = 'a'; $encoding = 'ISO-8859-1'; $substitute = 65; $dir = '/tmp'; $delay = 400000;
    } else {
        $name = 'b'; $encoding = 'UTF-16'; $substitute = 66; $dir = '/usr'; $delay = 100000;
    }
    spl_autoload_register(function ($class) use ($name) {});
    spl_autoload_extensions(".$name");
    mb_internal_encoding($encoding);
    mb_substitute_character($substitute);
    stream_wrapper_register("x$name", 'Wrapper');
    stream_filter_register("x.$name", 'Filter');
    stream_context_set_default(['http' => ['user_agent' => $name]]);
    chdir($dir);
    @trigger_error("from $name", E_USER_WARNING);
    @Transliterator::create('NoSuchTransliteratorId');
    usleep($delay);
    echo json_encode(['start' => $start, 'end' => snapshot()]);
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
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

[$a, $b] = $tester->multiRequest([['query' => 'who=a'], ['query' => 'who=b', 'delay' => 100000]], readTimeout: 10000);
foreach (['a' => $a, 'b' => $b] as $name => $response) {
    $state = json_decode($response->getBody(), true);
    echo "$name starts from: ", json_encode($state['start']), "\n";
    echo "$name ends with:   ", json_encode($state['end']), "\n";
}
echo 'after:            ', $tester->request(query: 'who=peek')->getBody(), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
a starts from: {"loaders":1,"extensions":".inc,.php","mb_encoding":"UTF-8","mb_substitute":63,"wrappers":[],"filters":[],"user_agent":null,"cwd":"boot","last_error":null,"intl_error":false}
a ends with:   {"loaders":2,"extensions":".a","mb_encoding":"ISO-8859-1","mb_substitute":65,"wrappers":["xa"],"filters":["x.a"],"user_agent":"a","cwd":"\/tmp","last_error":"from a","intl_error":true}
b starts from: {"loaders":1,"extensions":".inc,.php","mb_encoding":"UTF-8","mb_substitute":63,"wrappers":[],"filters":[],"user_agent":null,"cwd":"boot","last_error":null,"intl_error":false}
b ends with:   {"loaders":2,"extensions":".b","mb_encoding":"UTF-16","mb_substitute":66,"wrappers":["xb"],"filters":["x.b"],"user_agent":"b","cwd":"\/usr","last_error":"from b","intl_error":true}
after:            {"loaders":1,"extensions":".inc,.php","mb_encoding":"UTF-8","mb_substitute":63,"wrappers":[],"filters":[],"user_agent":null,"cwd":"boot","last_error":null,"intl_error":false}
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-state-overlap.worker.src.php');
?>
