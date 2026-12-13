# Example: a Symfony application as a worker script

Sketches in the shape used by the benchmarks. They were **not run as written**; the
measured Symfony probe and benchmark used a kernel pool like the second example (see
`ISOLATION.md` and `../BENCHMARKS.md`). `php_worker_handle_request()` exists only in the FPM SAPI,
for the script of a pool with `worker.script`.

## Worker mode (`worker.concurrency` 1, one request at a time)

```php
<?php
// /var/www/app/worker.php
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/vendor/autoload.php';

// Boot once per child: container, routes, Doctrine configuration and so on.
$kernel = new Kernel('prod', false);
$kernel->boot();

while (php_worker_handle_request(function () use ($kernel) {
    // Runs once per request. $_SERVER, $_GET, $_POST, $_COOKIE and php://input are this request's.
    $request  = Request::createFromGlobals();
    $response = $kernel->handle($request);
    $response->send();
    $kernel->terminate($request, $response);
})) {
    // Between requests. Symfony's kernel resets its own services (services_resetter)
    // when no request is running, so nothing more is needed in the simple case.
}
```

```ini
[www]
pm = static
pm.max_children = 8
worker.script = /var/www/app/worker.php
```

The engine resets the request state it knows about between requests (superglobals, headers,
output buffers, ini changes, error and exception handlers, shutdown functions; see
`ISOLATION.md`). The application resets what it keeps itself, here through Symfony's resetter.

## Async worker mode (`worker.concurrency` above 1)

Several requests are in flight in one child at the same time, each in its own fiber. A kernel
that holds per-request state (the request stack, the token storage, Doctrine's unit of work)
must not be shared between them, so each request takes a booted kernel from a small pool:

```php
<?php
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/vendor/autoload.php';

$pool = [];                                   // idle, booted kernels
$boot = static function (): Kernel {
    $kernel = new Kernel('prod', false);
    $kernel->boot();
    return $kernel;
};

while (php_worker_handle_request(function () use (&$pool, $boot) {
    $kernel = array_pop($pool) ?? $boot();     // one kernel per request in flight
    try {
        $request  = Request::createFromGlobals();
        $response = $kernel->handle($request);
        $response->send();
        $kernel->terminate($request, $response);
    } finally {
        $pool[] = $kernel;                     // back to the pool after the request
    }
})) {}
```

```ini
[www]
pm = static
pm.max_children = 4
worker.script = /var/www/app/worker.php
worker.concurrency = 16
```

Application code stays synchronous. When it waits on a socket, PostgreSQL, curl or `sleep()`,
the child runs another request and comes back when the wait is over.

## What to watch

- **A kernel per request in flight.** The Symfony probe in `ISOLATION.md` found that one
  shared kernel gave a wrong request stack, router or logged-in user in 18 of 300 overlapping
  requests, and that a kernel per request in flight gave 300 of 300 correct. An extra booted
  kernel cost about 0.1 MB and 1.5 ms in that probe [run].
- **A database connection per request in flight.** A connection that two overlapping requests
  use inside transactions will mix them up. Use a pool of connections taken and returned, or
  a connection per kernel. Session settings on a connection that is returned to a pool can leak
  to the next request that takes it (see `MIGRATING.md`).
- **Static properties and `$_ENV` are shared** by the requests in flight (`ISOLATION.md`).
- **Code coverage and profiling** with xdebug or pcov need `worker.concurrency = 1`
  (`../ECOSYSTEM-COMPATIBILITY.md`, section 5).

## FrankenPHP

The same idea with `frankenphp_handle_request()` and a Caddyfile option instead of the pool
setting. The branch has a kernel-pool example worker at `testdata/async/kernel-pool.php`:
[jwage/frankenphp#1](https://github.com/jwage/frankenphp/pull/1).

```caddyfile
frankenphp {
	worker /app/public/worker.php {
		num 4
		concurrency 32
	}
}
```
