# Writing an extension that works in worker and async worker mode

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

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

The hook is process wide, and so is the helper pool behind `php_offload_run()`. A
runtime installs the handler once with `php_io_wait_set_handler()`, before its PHP
threads start; the handler is called from every PHP thread and must find the
calling thread's scheduler itself (a thread-local pointer, say; `php_scheduler_io_wait()`
does), because it gets
no context argument. The pool (`php_offload_set_max_threads()`) is shared by all
threads; `flock` and `waitpid` poll through the hook and hold no helper thread.
A debug ZTS build asserts when a second thread installs a different handler.

A call that waits for the network or a file should let other requests run.

- PHP streams already do. Use them when you can.
- For your own sockets or a client library with a non-blocking interface, wait on
  the descriptor with `php_io_wait(fd, events, timeout_ms)` instead of `poll()`.
  Without a worker it is a plain poll. `php_io_wait_can_yield()` tells you whether
  it can run something else, so that you can choose the non-blocking interface only
  then. `ext/pgsql/php_pgsql_async.h` and `ext/sockets/sockets.c` show both.
- For a call that cannot be made non-blocking (a name lookup, a library function),
  `php_offload_run(fn, arg)` runs it on a helper thread. A call that can wait for
  a long time (another request or a process decides when it ends) must not use up
  the small pool: poll it with a pause (see `php_flock_yielding()`) or use
  `php_offload_run_copy()`. `fn`
  must use plain C only: no Zend allocator, no PHP errors, no globals. Copy what
  it needs into `arg` first.

If none of these fits, say so in the extension's documentation: such a call holds
every request of the child while it runs.

## 4. The check for blocking calls

`sapi/fpm/tests/check-blocking-io.php` scans `main/`, `Zend/`, `ext/*` and `sapi/`
(not `sapi/fpm`) for calls that can wait for something outside the process
(`read`, `write`, `connect`, `poll`, `flock`, `waitpid`, name lookups, `popen`,
libpq, libmysqlclient and so on), and compares them with
`sapi/fpm/tests/check-blocking-io-allowlist.php`. Every call site has a row there
with a class and a reason:

- `HOOKED`: waits through `php_io_wait()` or a helper built on it.
- `THREAD`: runs on a helper thread (`php_offload_run[_copy]()`).
- `CANNOT BLOCK`: cannot wait for anything outside the process.
- `LISTED`: blocks, and `BLOCKING-IO.md` says so.

Run it from the source root: `php sapi/fpm/tests/check-blocking-io.php` (add
`--counts` for the class totals, `--dump` to list every site, `--root=DIR` to scan
another tree). It exits 1 for a call that no row accounts for, for a row that
matches nothing (stale), and for a row whose call count is no longer right. Run it
on the tree with all topics merged: a branch without its siblings lacks some of the
code the rows name. When you add an extension that does IO, make the new calls wait
through the hook, or add rows that say why they need not; do not widen a pattern to
silence the check.

## 5. Waiting for work that your own threads do, and running PHP in a thread

An extension that hands work to threads of its own (ext-parallel's `Runtime`, a
thread pool for a library) and lets the request wait for the result has two
problems in async mode, both about the waiting request, not the thread.

**The wait must go through the hook.** `pthread_cond_wait()` on the thread's result
holds the whole child: the scheduler is not told, and the other requests of the
thread stop for as long as the work takes (measured with ext-parallel: three
`Future::value()` on 400 ms tasks take 1.2 s). Ways to do it, cheapest first:

1. *Let the user poll.* A cheap `done()` that never blocks, and `usleep()` in a
   loop, gives way through the hook with no change to the extension.
   BLOCKING-IO.md ("Running blocking code in parallel threads") has the numbers:
   the cost is the pause (latency) and a few microseconds of CPU per poll.
2. *Wait in `php_offload_run()`.* `value()` can run the condition-variable wait on a
   helper thread of the pool while the request is suspended:

   ```c
   if (php_io_wait_can_yield()) {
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
   `php_io_wait(fd, POLLIN, timeout_ms)`. No helper thread, no latency beyond the
   scheduler's, any number of waiters. Sketch of the contract an extension needs
   (not in php-src: nothing in the tree would use it, and an extension has to
   change to call it either way):

   ```c
   /* in the waiter, request thread */
   lock(obj);
   while (!obj->ready) {
       if (!php_io_wait_can_yield()) { cond_wait(obj); continue; }
       obj->waker_fd = ensure_waker(obj);     /* created once, closed with obj */
       unlock(obj);
       php_io_wait(obj->waker_fd, POLLIN, -1);  /* the request is set aside */
       drain(obj->waker_fd);
       lock(obj);
   }
   unlock(obj);

   /* in the thread that finishes */
   lock(obj); obj->ready = true; cond_broadcast(obj); if (obj->waker_fd >= 0) write(obj->waker_fd, &one, 8); unlock(obj);
   ```

   `php_io_wait()` can bail out (the request is being torn down): nothing may be
   locked across it, and the descriptor must belong to an object that outlives the
   thread's write, as above. Do the same for the destructor that joins a thread
   (a `Runtime` with a running task), which otherwise blocks the child.

**A PHP thread of your own is not a request thread.** If the extension runs PHP in
a thread (it calls `php_request_startup()` and executes user code there):

- The IO wait handler is called from that thread too and is `poll()` there;
  `php_io_wait_can_yield()` is false (see IO-HOOK.md, "Threads that are not request
  threads"). A thread that uses a scheduler-aware API (`php_offload_run()`,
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
  Use `php_io_wait` or `php_offload_run`.
- Does it keep a connection in a global and share it? Under concurrency two
  requests must not use one connection at once.
- Test it with two overlapping requests: `sapi/fpm/tests/worker-async-*.phpt`.
- Does it wait for a thread of its own (`pthread_cond_wait`, `pthread_join`)? That holds the child:
  see section 5.
