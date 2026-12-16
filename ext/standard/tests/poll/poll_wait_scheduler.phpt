--TEST--
Io\Poll: Context::wait() parks the request on the scheduler's provider, in every backend, and waits out its timeout
--EXTENSIONS--
zend_test
--SKIPIF--
<?php
if (PHP_OS_FAMILY === 'Windows') die("skip no scheduler on Windows");
?>
--FILE--
<?php

$tested = 0;
$failures = [];
$marks = [];
$r = zend_test_scheduler_probe(function () use (&$tested, &$failures, &$marks) {
    if (zend_test_scheduler_request() === 1) {
        // another request: runs while the first one waits
        usleep(100000);
        $marks['other'] = hrtime(true);
        return;
    }
    foreach (Io\Poll\Backend::cases() as $backend) {
        if (!$backend->isAvailable() || $backend === Io\Poll\Backend::Auto) {
            continue;
        }
        $tested++;
        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $context = new Io\Poll\Context($backend);
        $watcher = $context->add(new StreamPollHandle($a), [Io\Poll\Event::Read]);

        $start = hrtime(true);
        $events = $context->wait(Time\Duration::fromMilliseconds(300));
        if (count($events) !== 0 || (hrtime(true) - $start) / 1e6 < 295) {
            $failures[] = $backend->name . ': timeout';
        }
        $marks['first'] ??= hrtime(true);

        fwrite($b, "x");
        $events = $context->wait(Time\Duration::fromSeconds(5));
        if (count($events) !== 1 || $events[0] !== $watcher) {
            $failures[] = $backend->name . ': ready';
        }
    }
    // a wait with no descriptor is a sleep
    $context = new Io\Poll\Context(Io\Poll\Backend::Poll);
    $start = hrtime(true);
    $failures[] = count($context->wait(Time\Duration::fromMilliseconds(100))) . ' events';
    $failures[] = (hrtime(true) - $start) / 1e6 >= 95 ? 'slept' : 'early';
}, 2);
var_dump($tested > 0, $failures);
var_dump($marks['other'] < $marks['first']);
?>
--EXPECT--
bool(true)
array(2) {
  [0]=>
  string(8) "0 events"
  [1]=>
  string(5) "slept"
}
bool(true)
