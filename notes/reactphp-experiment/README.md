# Blocking code in a ReactPHP loop

An experiment, not part of the FPM patch, written for the earlier IO hook design (a process wide
handler, `php_io_wait_handler`; archived on `archive/own-hook-*`). The extension and scripts here
do not build against the current API of php-src PR 23997 (`php_io_run()`, a per-thread provider) and
were not ported. The results below are from the earlier layout.

An experiment: does existing blocking code overlap
inside a ReactPHP event loop when PHP core's IO hook (`php_io_wait_handler`) is
pointed at the loop?

- `reactio.c`: a 100-line extension that installs the hook and forwards every
  wait to a PHP callable while the code runs inside a fiber.
- `scheduler.php`: the callable. It suspends the fiber, registers the file
  descriptors and the timeout with ReactPHP's loop, and resumes the fiber when
  the loop reports readiness. `spawn()` runs a function in its own fiber.
- `test1.php`: 10 fibers, each running unmodified blocking code (`usleep`,
  `file_get_contents` over HTTP, curl, PDO pgsql, a pipe read; about 1 s of
  waiting each). `slow.php` is the slow HTTP endpoint.
- `server-hook.php`: a ReactPHP HTTP server that runs an unmodified Symfony
  kernel with a blocking PDO controller, one fiber per request.

Results (14 cores, `wrk -c128`):

- `test1.php`: 10.1 s one after another, 1.4 s in the loop.
- Symfony page with a 20 ms Postgres wait: 4,988 req/s with 2 processes, 5,827
  with 7, 5,958 with 14. A version rewritten for async (non-blocking Postgres
  client in the controller) measured 5,233, 5,844 and 5,832 on the same
  machine, so the unmodified code is as fast.

Limits: the app must be safe for overlapping requests (the controller here keeps
a pool of connections, not one shared connection), and only the IO paths wired
to the hook overlap.

`WhoAmIController.php` shows the limit: it reads `RequestStack` after a wait and,
with overlapping requests, sees another request (ISOLATION.md, "Frameworks").
