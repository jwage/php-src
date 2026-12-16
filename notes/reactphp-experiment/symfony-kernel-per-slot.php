<?php
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require __DIR__ . '/vendor/autoload.php';

// one booted kernel per request in flight: nothing is shared between overlapping requests
$idle = [];
$booted = 0;
while (php_worker_handle_request(function () use (&$idle, &$booted) {
    $kernel = array_pop($idle);
    if ($kernel === null) {
        $kernel = new Kernel('prod', false);
        $kernel->boot();
        $booted++;
    }
    try {
        $request = Request::createFromGlobals();
        $response = $kernel->handle($request);
        $response->send();
        $kernel->terminate($request, $response);
    } finally {
        $idle[] = $kernel;
    }
})) {
}
