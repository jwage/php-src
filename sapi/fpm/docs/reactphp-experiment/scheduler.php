<?php
// Userland side: turns every php_io_wait() inside a fiber into "suspend this fiber, let the ReactPHP loop run".
use React\EventLoop\Loop;
use React\Promise\Deferred;

const POLLIN = 1; const POLLOUT = 4; const POLLERR = 8; const POLLHUP = 16;

function install_react_scheduler(): void {
    reactio_set_handler(function (array $fds, int $timeoutMs): array {
        $fiber = Fiber::getCurrent();
        $revents = array_fill(0, count($fds), 0);
        $streams = []; $timer = null; $done = false;
        $finish = function () use (&$done, &$streams, &$timer, &$revents, $fiber) {
            if ($done) return;
            $done = true;
            foreach ($streams as [$kind, $s]) { $kind === 'r' ? Loop::removeReadStream($s) : Loop::removeWriteStream($s); fclose($s); }
            if ($timer) Loop::cancelTimer($timer);
            $fiber->resume($revents);
        };
        foreach ($fds as $i => [$fd, $events]) {
            if ($events & POLLIN) {
                $s = fopen("php://fd/$fd", 'r'); $streams[] = ['r', $s];
                Loop::addReadStream($s, function () use ($i, &$revents, $finish) { $revents[$i] |= POLLIN; $finish(); });
            }
            if ($events & POLLOUT) {
                $s = fopen("php://fd/$fd", 'w'); $streams[] = ['w', $s];
                Loop::addWriteStream($s, function () use ($i, &$revents, $finish) { $revents[$i] |= POLLOUT; $finish(); });
            }
        }
        if ($timeoutMs >= 0) {
            $timer = Loop::addTimer($timeoutMs / 1000, $finish);
        }
        return Fiber::suspend();
    });
}

/** Run $fn in its own fiber; the promise settles when it returns. */
function spawn(callable $fn): React\Promise\PromiseInterface {
    $d = new Deferred();
    $f = new Fiber(function () use ($fn, $d) {
        try { $d->resolve($fn()); } catch (Throwable $e) { $d->reject($e); }
    });
    $f->start();
    return $d->promise();
}
