<?php
// ReactPHP HTTP server running the UNMODIFIED Symfony app (blocking PDO controller).
// Blocking waits become fiber switches through the php_io_wait hook (reactio extension).
require '/tmp/sf/app/vendor/autoload.php';
require '/tmp/react/vendor/autoload.php';
require '/scratch/reactio/scheduler.php';

use Psr\Http\Message\ServerRequestInterface;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use Symfony\Component\HttpFoundation\Request;

$kernel = new App\Kernel('prod', false);
$kernel->boot();
install_react_scheduler();

$http = new HttpServer(function (ServerRequestInterface $psr) use ($kernel) {
    return spawn(function () use ($psr, $kernel) {
        $uri = $psr->getUri();
        $request = Request::create($uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : ''), $psr->getMethod());
        $response = $kernel->handle($request);
        $headers = [];
        foreach ($response->headers->allPreserveCase() as $name => $values) {
            $headers[$name] = $values;
        }
        $body = $response->getContent();
        $kernel->terminate($request, $response);

        return new Response($response->getStatusCode(), $headers, $body);
    });
});
$http->listen(new SocketServer('127.0.0.1:' . ($argv[1] ?? 8000), ['tcp' => ['so_reuseport' => true, 'backlog' => 4096]]));
