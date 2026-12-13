# Questions people ask

**Is this a new server?** No. It is PHP-FPM. The pool configuration gets two
settings, and nginx or Apache still talk FastCGI to it.

**Does my code need to change?** Worker mode needs a worker script and an
application that survives many requests in one process. Async worker mode
additionally needs code that is safe when requests overlap in one process. No
async API, no `await`, no event loop in application code.

**What is the difference from FrankenPHP worker mode?** The same worker idea,
inside PHP-FPM, so existing FastCGI deployments, process management and
monitoring stay. Async mode goes further: one child runs many requests and
switches between them while they wait for IO. FrankenPHP workers handle one
request at a time per thread.

**Which calls give way to other requests?** See [BLOCKING-IO.md](BLOCKING-IO.md).

**What if one request crashes?** Every request running in that child ends with
it. The master starts a new child. Use fewer requests per child if that matters
more than density.

**Does `max_execution_time` work?** It is counted for the time the request ran,
not for the time it waited.

**Does `request_terminate_timeout` work?** In async mode a request that has run past it
and is waiting is aborted. One stuck in CPU code, or in a call that blocks the
whole child, is not interrupted. The request is answered with a 500, its handler is
not called again, and the worker script is restarted once the other requests in flight
are done (so its boot code runs again): a request that was stopped half way leaves the
application in an unknown state (`worker-async-terminate-once.phpt`).

**Does it work with opcache, JIT, xdebug, New Relic and other extensions?**
See [EXTENSION-STATUS.md](EXTENSION-STATUS.md) for the review of bundled extensions. Third
party extensions that keep request state in globals need the same care as in any
long-lived process. Code coverage and profiling with xdebug or pcov are process state,
not request state: with overlapping requests the windows of one request are cut by
the next, so use `worker.concurrency = 1` when collecting coverage. The extensions
load and run in worker mode without crashing, but this was tested on NTS only (see
[ECOSYSTEM-COMPATIBILITY.md](../ECOSYSTEM-COMPATIBILITY.md)).

**Which platforms?** Linux, macOS and BSD, NTS and ZTS. FPM does not exist on
Windows.

**Which `pm` setting?** `pm = static` is what the tests and benchmarks use. A
child reports itself to the process manager as one unit, whether it runs one
request or several. `pm = dynamic` and `pm = ondemand` with `worker.concurrency = 3`
are covered by `worker-async-pm-dynamic.phpt` and `worker-async-pm-ondemand.phpt`:
a burst of more requests than one child holds is answered in full and in parallel, a
child that goes idle while a long request is still in flight does not lose it
(the process manager's idle kill is a graceful quit, which drains), and the pool
serves on after the number of children changed. A child with nothing in flight counts
as idle again, so `pm = dynamic` trims above `pm.max_spare_servers` and
`pm = ondemand` reaps after `pm.process_idle_timeout` (`worker-async-pm-idle.phpt`).

## Known limits (decided, not fixed)

- **Thundering herd on the listen socket.** With `worker.concurrency` above 1 every
  child that has a free slot polls the shared listening socket, so when a connection
  arrives all of them wake, one wins `accept()` and the others get `EAGAIN` (counted as
  harmless: "lost the race for a connection"). The cost is one extra wakeup and one
  system call per idle child per connection; it is not measured and grows with
  `pm.max_children`. The fix on Linux would be `EPOLLEXCLUSIVE`, which needs the
  scheduler to wait on an epoll instance instead of `php_poll2()`; that is a larger
  change than the problem so far justifies, and the other platforms have no
  equivalent, so it is left. Blocking `accept()` (concurrency 1) is not affected: the
  kernel wakes one waiter.
- **`pm.max_requests` is reached, not obeyed to the request.** A request is counted
  when its response is sent. The child then stops taking new connections, but the
  requests already in flight finish, so a child serves up to `worker.concurrency - 1`
  requests more than `pm.max_requests` (`worker-async-max-requests.phpt` checks that
  none is dropped).
- **`catch_workers_output` interleaves overlapping requests.** The child's standard
  output and error are one pipe per child and the master splits it into lines, but
  nothing marks which request wrote a line. With requests in flight, lines of
  different requests follow each other in the log in the order they were written.
  Log a request identifier yourself if you need to tell them apart.
