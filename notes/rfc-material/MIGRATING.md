# Moving an application to worker mode, then to async worker mode

Do the steps in order. Each one can be tested and rolled back on its own; the
pool configuration is the only thing that changes between them.

## 1. Classic mode (where you are)

Nothing to do. A pool without `worker.script` behaves exactly as before.

## 2. Worker mode

1. Write a worker script. Boot the application once, then loop:

   ```php
   <?php
   require __DIR__ . '/vendor/autoload.php';

   $kernel = new App\Kernel('prod', false);
   $kernel->boot();

   while (php_worker_handle_request(function () use ($kernel) {
       $request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
       $response = $kernel->handle($request);
       $response->send();
       $kernel->terminate($request, $response);
   })) {
   }
   ```

2. Point a pool at it: `worker.script = /var/www/app/worker-app.php`. Keep nginx or
   Apache as it is.
3. Check what survives from one request to the next: static properties,
   singletons, container services that hold request data, open connections,
   and anything cached in a global. Framework runtimes already reset what they
   own (Symfony `reset()`, Laravel Octane listeners); your own code may not.
4. Use `pm.max_requests` to recycle children if something leaks.

Applications that are not written for a long-lived process (many CMSs, code
that calls `exit()` deep in the stack, scripts that define functions at the top
of the request file) stay in classic mode.

## 3. Async worker mode

Add `worker.concurrency = N`. Start with 4 to 8, raise it while the throughput
of a child grows and memory stays acceptable.

Before turning it on, make sure the application is safe for requests that
overlap in one process. See [ISOLATION.md](ISOLATION.md): request data in static
properties, in `define()`d constants, in shared singletons or in globals will mix
between requests. The usual culprits:

- a service that stores the current user or tenant
- a database connection used for a transaction by two requests at once; use one
  connection per request (a pool of idle connections taken and returned)
- `session_set_save_handler()` called inside a request: the handler is shared by
  every request of the child; register it once before the loop (sessions
  themselves are per request)
- code that calls `setlocale()`, `putenv()`, `umask()`, `assert_options()`,
  `register_tick_function()` or `mb_regex_set_options()` and expects it to stay put:
  these belong to the process and are shared by the requests in flight (`chdir()` is
  kept per request, see ISOLATION.md)
- code coverage or profiling with xdebug or pcov: these keep their state in the process,
  so with overlapping requests the results of one request are cut short by the next;
  collect coverage with `worker.concurrency = 1`

Then measure. The gain comes from requests that wait: database queries, HTTP calls
to other services, slow clients. A request that only computes gains nothing and
slows its neighbours by its CPU time.

## Reloading and stopping

As in classic mode, requests in flight finish on `SIGUSR2` (reload) and `SIGQUIT`
(graceful stop) only if `process_control_timeout` is set (for example `10s`); with
the default of 0 the master follows `SIGQUIT` with `SIGTERM` at once. In async
mode one child may hold up to `worker.concurrency` requests, so choose a timeout
longer than your slowest request.

## Rolling back

Remove `worker.concurrency`, then `worker.script`, and reload the pool.
