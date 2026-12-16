--TEST--
FPM: worker mode - ext-parallel: a thread that is not a request thread does not read the cookies, the headers or the connection of a request, and fastcgi_finish_request() does nothing there
--SKIPIF--
<?php include "skipif.inc"; require_once "worker-parallel.inc"; parallel_skip_unless_loadable(); ?>
--FILE--
<?php

require_once "worker-parallel.inc";

/* ext-parallel gives the thread of a runtime the server context of the request that created it:
 * the connection object of its owner. What the owner thread owns (its environment, which holds the
 * cookies and the headers, and its connection) is not the thread's to read, finish or close:
 * another client's request can already be in that object. */
$script = parallel_script('worker-parallel-connection', <<<'BODY'
    if ($_GET['mode'] === 'inside') {
        $runtime = new Runtime();
        $future = $runtime->run(function () {
            return json_encode([
                'cookie' => $_COOKIE,
                'getenv' => getenv('HTTP_COOKIE'),
                'headers' => getallheaders(),
                'server' => $_SERVER['HTTP_X_PRIVATE'] ?? null,
                'finish' => fastcgi_finish_request(),
            ]);
        });
        echo json_encode(['own_cookie' => $_COOKIE, 'own_headers' => getallheaders()['X-Private'] ?? null, 'thread' => json_decode(parallel_wait($future), true)]);
    } elseif ($_GET['mode'] === 'start') {
        static $keep = [];
        $keep[] = $runtime = new Runtime();
        $runtime->run(function () {
            usleep(300000);
            // the next request is served in the same connection object by now
            fastcgi_finish_request();
        });
        echo 'started';
    } else {
        echo 'peer-1;';
        flush();
        usleep(700000);
        echo 'peer-2;';
    }
BODY);

foreach ([['concurrency' => 1, 'threads' => 1], ['concurrency' => 2, 'threads' => 2]] as $config) {
    echo "== concurrency {$config['concurrency']}, threads {$config['threads']}\n";
    $tester = new FPM\Tester(parallel_config($script, ...$config));
    parallel_start($tester);

    $answer = json_decode($tester->request(query: 'mode=inside', headers: ['HTTP_COOKIE' => 'session=secret', 'HTTP_X_PRIVATE' => 'private'])->getBody(), true);
    echo 'request thread: ', json_encode([$answer['own_cookie'], $answer['own_headers']]), "\n";
    echo 'other thread: ', json_encode($answer['thread']), "\n";

    // a thread that is still running when the connection object serves the next request does not finish it
    echo $tester->request(query: 'mode=start')->getBody(), "\n";
    echo 'peer: ', $tester->request(query: 'mode=peer')->getBody(), "\n";

    $tester->terminate();
    $tester->expectLogTerminatingNotices();
    $tester->close();
}

?>
Done
--EXPECT--
== concurrency 1, threads 1
request thread: [{"session":"secret"},"private"]
other thread: {"cookie":[],"getenv":false,"headers":[],"server":null,"finish":false}
started
peer: peer-1;peer-2;
== concurrency 2, threads 2
request thread: [{"session":"secret"},"private"]
other thread: {"cookie":[],"getenv":false,"headers":[],"server":null,"finish":false}
started
peer: peer-1;peer-2;
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-parallel-connection.worker.src.php');
?>
