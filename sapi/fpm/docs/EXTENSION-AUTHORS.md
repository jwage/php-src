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

