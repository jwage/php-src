# Writing an extension that works in worker and async worker mode

Updated 2026-12-14 for the IO layer on the API of php/php-src pull request 23997 (`IO-HOOK.md`). Names are those of `main/php_io_hooks.h`, `main/php_io_hooks_ext.h` and `main/php_offload.h`.

Worker mode does not run `RINIT` and `RSHUTDOWN` for each request: the child
boots once. Async mode also switches between requests while they wait. An
extension has three things it can do about it.

## 1 and 2. Register the request state: one entry

All request state, the core's and every extension's, is described by one entry in
one registry (`main/php_request_context.h`). An entry has up to three parts:
`reset` (what `RSHUTDOWN` would have undone), `suspend` and `resume` (how to move
the state aside while another request runs, async mode only).

```c
static void my_suspend(void *state)
{
    /* move the running request's values into state, leave the globals as a
     * request that has not done anything yet would find them */
}

static void my_resume(const void *state)
{
    /* drop what the globals hold, take over state */
}

static void my_reset(php_request_reset_phase phase, bool others_running)
{
    if (phase == PHP_REQUEST_RESET_END && !others_running) {
        /* what RSHUTDOWN would have undone */
    }
}

static const php_request_state_ops my_ops = {
    .name = "my_ext",
    .description = "the last error of my_function(), the parser in use",
    .size = sizeof(my_state),
    .suspend = my_suspend,
    .resume = my_resume,
    .reset = my_reset,
    /* required: PHP_REQUEST_STATE_SCOPE_REQUEST (the whole request shares it) or
     * PHP_REQUEST_STATE_SCOPE_CONTEXT (one flow of execution owns it); see
     * REQUEST-CONTEXT.md, "Scope". Nothing switches on it yet */
    .scope = PHP_REQUEST_STATE_SCOPE_CONTEXT,
};

PHP_MINIT_FUNCTION(my_ext)
{
    php_request_state_register(&my_ops);
    return SUCCESS;
}
```

- `reset` is called with `PHP_REQUEST_RESET_END` when a request ends, and with
  `PHP_REQUEST_RESET_BASELINE` once after the
  worker script has booted, so that what the script set up is kept and what a
  request sets is dropped. `others_running` is true when other
  requests of the child are still running: do not touch state that belongs to
  them. Anything you free in `RSHUTDOWN` that a request can set belongs here:
  error codes, flags, caches tied to a request.
- `suspend`/`resume` are needed if a request keeps something in module globals
  across a wait (the last error of a function, a parser's current document, a
  pointer set for the duration of a call). They run on every switch, so they must
  be cheap and must not allocate persistent memory. See `ext/random/random.c`,
  `ext/json/json.c` and `ext/soap/soap.c`.
- State that is shared on purpose (a process wide setting, a cache, persistent
  connections) is registered with `.flags = PHP_REQUEST_STATE_SHARED`, without
  `size`, `suspend` and `resume`. It is not switched, but it is documented, and it
  may have a `reset`. Each shared reset checks
  `others_running` itself.
- Order is the order of registration: `resume` and the baseline reset run in that
  order, `suspend` and the end reset the other way round. Core entries come first; yours
  come after, in MINIT order. If your state depends on another module's, register
  after it.
- `name` should be the module's name, or start with it and a dot
  (`"my_ext.cache"`): the debug-build audit (`PHP_REQUEST_STATE_AUDIT=1`, or
  `zend_test_request_state_audit()`) lists loaded modules with an `RSHUTDOWN`
  and no entry of that name.
- The conformance test, `ext/zend_test/tests/request_state_conformance.phpt`,
  fails for a registered entry without a case. Add one: it is a first request that
  sets the state, a second that must not see it, and a third (the first one,
  resumed) that must find it again.
- `sapi/fpm/docs/isolation-table.php --update` regenerates the table in
  ISOLATION.md from the registry. Do not edit the table by hand.

## Choosing the scope, and the ABI of an entry

Every entry must set `.scope`; zero (`UNSET`) is refused with a fatal error when the
module starts, in release builds too. `PHP_REQUEST_STATE_SCOPE_CONTEXT` means the state
is the result of a call a flow just made or a setting one flow owns (an error code
read after the call, a default timezone, a random sequence); `..._REQUEST` means all
flows of one request would share it (registered handlers, the session). If unsure,
ask: could two flows of one request reasonably see different values? Yes: context.

`php_request_state_ops` has no version or size field: an extension compiled against
another layout is refused by the module API number check, like every other struct of
the engine, and the registry copies nothing out of an entry but its pointers. Add
fields only at the end and keep zero as "not set".

## 3. Wait without holding the child

There is one IO provider per PHP thread, installed by whoever runs the thread (the scheduler does,
for FPM async mode) with `php_io_hooks_ext_register()`. An extension does not register a
provider; it describes its waits as operations, and the provider decides what to do with them.
Without a provider the same calls wait as plain code does. The helper pool behind `php_offload_run()`
is process wide (`php_offload_set_max_threads()` is for the runtime to call, before its threads
start); `flock` and `waitpid` pause with a Timer operation and hold no helper thread. A thread
that no scheduler runs has no provider and `php_io_can_yield()` is false there.

A call that waits for the network or a file should let other requests run.

- PHP streams already do. Use them when you can.
- For your own sockets or a client library with a non-blocking interface, wait on the descriptor
  with `php_io_poll()` (pass `NULL` as the stream for a descriptor no stream owns) instead of
  `poll()`; `php_io_poll_ex()` takes the handle of a registrant that is not a stream. For other
  calls use the wrappers of the same family: `php_io_recv()`, `php_io_send()`, `php_io_connect()`,
  `php_io_accept()`, `php_io_sleep()`, `php_io_waitpid()`, `php_io_getaddrinfo()`. Deadlines are
  absolute (`php_deadline`, built with `php_io_deadline_from_ms()` and the like); a provider that
  wakes early with nothing ready is a wakeup, not a timeout, so wait again until the deadline.
  `php_io_can_yield()` tells you whether the caller can be parked now, so that you choose the
  non-blocking interface only then. `ext/pgsql/php_pgsql_async.h` and `ext/sockets/sockets.c` show
  both.
- For a call that cannot be made non-blocking (a name lookup, a library function),
  `php_offload_run(fn, arg)` runs it on a helper thread while the caller is parked. A call that can
  wait for a long time (another request or a process decides when it ends) must not use up the
  small pool: poll it with a pause (see `php_flock_yielding()`) or use `php_offload_run_copy()`
  (the job works on a copy and is abandoned, with a callback, if the request is torn down).
  `fn` must use plain C only: no Zend allocator, no PHP errors, no globals. Copy what it needs into
  `arg` first. Both return false when the wait was cancelled: the exception is pending and the
  output is not to be read.
- Persistent connections: where `php_io_can_yield()` is true, do not share one between requests
  that can be suspended in the middle of a conversation (the core opens a normal connection for
  `pfsockopen`, `pg_pconnect` and PDO persistent for that reason).

### Cancellation

A wait can be cut short: the request is being aborted, a time limit expired, the client left. The
call then returns its failure value with `errno == ECANCELED` and an exception (the unwind
exception of `exit()`) pending. What to do, in this order:

1. Check right after the call, before anything changes `errno`: `php_io_failed_by_exception(ret)`
   (or `ret < 0 && errno == ECANCELED && EG(exception)`).
2. Release what you hold (locks, buffers, the library's connection state; close a connection that
   is in the middle of a command instead of waiting for the server).
3. Return failure.
4. Do not retry, do not treat it as a timeout, do not raise a warning or an error of your own.
   The exception is the report; a second message hides it.

Nothing may be locked across a wait that can be cancelled without a path that unlocks it. Do not
use `zend_bailout()` for your own cancellation inside a provider. A wait made while an exception
is already pending fails at once, so a loop that waits again after catching nothing ends.

## 4. The check for blocking calls

`sapi/fpm/tests/check-blocking-io.php` scans `main/`, `Zend/`, `ext/*` and `sapi/`
(not `sapi/fpm`) for calls that can wait for something outside the process
(`read`, `write`, `connect`, `poll`, `flock`, `waitpid`, name lookups, `popen`,
libpq, libmysqlclient and so on), and compares them with
`sapi/fpm/tests/check-blocking-io-allowlist.php`. Every call site has a row there
with a class and a reason:

- `HOOKED`: waits through an IO operation (`php_io_poll()` and the other wrappers) or a helper built on it.
  (The tool and its allowlist still use the names of the earlier design; see `README.md`.)
- `THREAD`: runs on a helper thread (`php_offload_run[_copy]()`).
- `CANNOT BLOCK`: cannot wait for anything outside the process.
- `LISTED`: blocks, and `BLOCKING-IO.md` says so.

Run it from the source root: `php sapi/fpm/tests/check-blocking-io.php` (add
`--counts` for the class totals, `--dump` to list every site, `--root=DIR` to scan
another tree). It exits 1 for a call that no row accounts for, for a row that
matches nothing (stale), and for a row whose call count is no longer right. Run it
on the tree with all topics merged: a branch without its siblings lacks some of the
code the rows name. When you add an extension that does IO, make the new calls wait
through the IO wrappers, or add rows that say why they need not; do not widen a pattern to
silence the check.

## 5. Waiting for work that your own threads do, and running PHP in a thread

An extension that hands work to threads of its own (ext-parallel's `Runtime`, a
thread pool for a library) and lets the request wait for the result has two
problems in async mode, both about the waiting request, not the thread.

**The wait must go through the provider.** `pthread_cond_wait()` on the thread's result
holds the whole child: the scheduler is not told, and the other requests of the
thread stop for as long as the work takes (measured with ext-parallel: three
`Future::value()` on 400 ms tasks take 1.2 s). Ways to do it, cheapest first:

1. *Let the user poll.* A cheap `done()` that never blocks, and `usleep()` in a
   loop, gives way through the provider with no change to the extension.
   BLOCKING-IO.md ("Running blocking code in parallel threads") has the numbers:
   the cost is the pause (latency) and a few microseconds of CPU per poll.
2. *Wait in `php_offload_run()`.* `value()` can run the condition-variable wait on a
   helper thread of the pool while the request is suspended:

   ```c
   if (php_io_can_yield()) {
       php_offload_run(wait_fn, &wait);   /* wait_fn: lock, pthread_cond_wait, unlock; plain C */
   } else {
       /* the blocking wait it has now */
   }
   ```

   This was prototyped against ext-parallel (a patch of about twenty lines to
   `Future::value()`, not part of this tree): 32 requests that wait for 0.5 s tasks
   finish in 0.61 s instead of 16 s. It holds one helper thread of the pool (4 by
   default, `worker.max_helper_threads`, at most 64) for every waiter whose task is
   not finished, so tasks that finish early queue behind waiters of long tasks;
   it suits a bounded number of waiters. The mutex and the condition variable
   must be taken on the helper thread (a mutex locked by the caller cannot be waited
   on elsewhere).
3. *A waker descriptor.* Give the object something the scheduler can poll: an
   `eventfd` (Linux) or a pipe that the finishing thread writes to, and wait with
   `php_io_poll(NULL, fd, POLLIN, &deadline)` (a `php_deadline`). No helper thread, no latency beyond the
   scheduler's, any number of waiters. Sketch of the contract an extension needs
   (not in php-src: nothing in the tree would use it, and an extension has to
   change to call it either way):

   ```c
   /* in the waiter, request thread */
   lock(obj);
   while (!obj->ready) {
       if (!php_io_can_yield()) { cond_wait(obj); continue; }
       obj->waker_fd = ensure_waker(obj);     /* created once, closed with obj */
       unlock(obj);
       int ret = php_io_poll(NULL, obj->waker_fd, POLLIN, &infinite);  /* the request is set aside */
       if (php_io_failed_by_exception(ret)) {
           return;                              /* cancelled: nothing locked, no retry */
       }
       drain(obj->waker_fd);
       lock(obj);
   }
   unlock(obj);

   /* in the thread that finishes */
   lock(obj); obj->ready = true; cond_broadcast(obj); if (obj->waker_fd >= 0) write(obj->waker_fd, &one, 8); unlock(obj);
   ```

   The wait can be cancelled (the request is being torn down): nothing may be
   locked across it, and the descriptor must belong to an object that outlives the
   thread's write, as above. Do the same for the destructor that joins a thread
   (a `Runtime` with a running task), which otherwise blocks the child.

**A PHP thread of your own is not a request thread.** If the extension runs PHP in
a thread (it calls `php_request_startup()` and executes user code there):

- That thread has no IO provider (the provider is per thread), so its waits are the core's own and
  `php_io_can_yield()` is false (see IO-HOOK.md, "Process wide, per thread"). A thread that uses a scheduler-aware API (`php_offload_run()`,
  `php_flock_yielding()`) runs the call itself; it never uses the pool.
- Do not copy `SG(server_context)` from the request into the thread. It is the
  request's connection and belongs to the request's thread, a request can be over and
  its object reused by the next one while the thread still runs. FPM worker mode
  detects a thread that is not the one that created the connection and sends its
  output to the child's stderr, gives it no FastCGI environment and no FastCGI log;
  other SAPIs have their own rules.
- Nothing of the request's state (output buffers, ini, headers, sessions, error
  handlers) is shared with such a thread, and `php_request_context_suspend()` /
  `resume()` are only ever called by the thread that owns the context. The thread
  must not call them.

## Checklist

- Does the entry set `.scope`? (Fatal when missing.)
- Does `RSHUTDOWN` reset something a request can set? Register an entry with a `reset`.
- Is a global read after a call that can wait? Give the entry `suspend` and `resume`.
- Is the state shared on purpose? Register it with `PHP_REQUEST_STATE_SHARED`, so it is
  documented.
- Is there a `poll`, `select`, blocking `recv`/`connect` or a library call that waits?
  Use `php_io_poll` (or another wrapper) or `php_offload_run`, and handle a cancelled wait (section 3).
- Does it keep a connection in a global and share it? Under concurrency two
  requests must not use one connection at once.
- Test it with two overlapping requests: `sapi/fpm/tests/worker-async-*.phpt`.
- Does it wait for a thread of its own (`pthread_cond_wait`, `pthread_join`)? That holds the child:
  see section 5.
