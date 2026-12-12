## 3. Wait without holding the child

A call that waits for the network or a file should let other requests run.

- PHP streams already do. Use them when you can.
- For your own sockets or a client library with a non-blocking interface, wait on
  the descriptor with `php_io_wait(fd, events, timeout_ms)` instead of `poll()`.
  it can run something else, so that you can choose the non-blocking interface only
  then. `ext/pgsql/php_pgsql_async.h` and `ext/sockets/sockets.c` show both.
  must use plain C only: no Zend allocator, no PHP errors, no globals. Copy what
  it needs into `arg` first.

If none of these fits, say so in the extension's documentation: such a call holds
every request of the child while it runs.

