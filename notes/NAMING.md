# Naming and developer-experience review

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

Status: applied (see the commits on fpm-worker-async); review of what `fpm-worker-async` adds (diff base `a994c624f0`, working tree
as of 2026-12-12, while `main/` and `fpm_worker.c` are being refactored). Nothing
was renamed when it was written. Counts come from `git grep` on the working tree, tests included
unless said otherwise. Rank: **B** breaks DX (an author or operator is misled or
cannot work out the right call), **C** confusing, **c** cosmetic.

Principles used:

1. A name that is not FPM-specific must not say FPM (a second SAPI, FrankenPHP,
   uses the hook and the state machinery).
2. One concept, one word, in code, ini, log, docs and tests.
3. php-src conventions: `php_` for `main/`, `zend_` for `Zend/`, `PHPAPI` /
   `ZEND_API` only for what extensions or SAPIs call, `<module>_request_reset`
   style hooks, ini and pool directives lower case with `.` or `_`, header
   `php_foo.h` with source `foo.c`.
4. Boolean parameters and hidden globals that act as extra parameters are the
   first thing to remove from a new API, because after release they cannot be.

## Summary of the main problems

- **`offload` names two different things.** `php_offload_run()` runs a call on a
  helper thread. `php_offload_flock()` and `php_offload_waitpid()` use no thread
  at all, they poll with a pause through the IO wait hook. The prefix lies for
  two of the five functions, and UPGRADING.INTERNALS repeats the mistake.
- **`php_request_reset(bool startup)` and its hook `reset(bool startup)`** are a
  boolean trap with a hidden second argument, the thread-local global
  `php_request_reset_others_in_flight`. `true` means "record the boot state",
  `false` means "drop what the request set". Nobody can guess that from a call.
- **The SAPI-side bookkeeping is 11 loose `PHPAPI` functions**
  (`php_request_ini_*`, `php_request_shutdown_functions_*`, `php_request_reset`,
  two globals) that a second SAPI must call in one exact order. `zend_test`
  already carries a hand copy of that order. They should be one begin and one end.
- **The ops callbacks are `suspend`/`resume` in the struct but `*_state_save` /
  `*_state_restore` in 16 files**, and `EXTENSION-AUTHORS.md` still teaches the
  old three-field `{size, save, restore}` struct and `php_request_reset_register()`,
  both gone.
- **The userland function is `fpm_handle_request()`**, a SAPI name on a feature
  that exists in FrankenPHP as `frankenphp_handle_request()` with the same shape.
- **"worker" already means a child process in php-fpm** (`fpm_worker_pool_s`,
  `catch_workers_output`, `fpm_worker_pool.c`), and now also means the script in
  `worker.script` / "worker mode". Docs must never use "worker" for the child.
- **Pool directives are named after the implementation, not after what an
  operator sees:** `worker.offload_threads` (helper threads) and
  `worker.slice_warning_ms` (a request that blocks the others). Three of the four
  directives are not documented in `www.conf.in`.
- **Docs use at least six names for the second tier and four for "several
  requests in one child"** (table in section 5).

---

## 1. Public C API

### 1.1 IO wait hook and offload

| Current name | Where used | Problem | Proposed | Why | Rank |
|---|---|---|---|---|---|
| `php_io_wait_func`, `php_io_wait_handler` | `main/php_network.h`, network.c, 13 files | Fine. `php_io_` is already the prefix of Jakub's `php_io.h` (copy API), not the same header | keep | The `php_io_*` prefix means "IO, as seen by PHP" in both places. Say in `php_io.h` where the wait lives, or move the declarations there (`php_io.h` already includes `php_network.h`) | c |
| `php_io_wait_set_handler()` | 3 files | Two ways to install: `IO-HOOK.md` "The contract" says "sets `php_io_wait_handler`", "Writing a runtime" says use `php_io_wait_set_handler()`; `reactphp-experiment/reactio.c` assigns the variable | keep the function; docs say only the function; drop `PHPAPI` from the variable once nothing outside `main/` assigns it (reads stay through the inline `php_pollfd_for_yielding`, so it may stay extern) | One way to do it; the setter is where the ZTS assert lives | C |
| `php_io_wait(fd, events, timeout_ms)` | 14 files | Fine name. Overlaps in purpose with `php_pollfd_for_yielding(fd, events, tv)`, same job, `timeval` instead of ms; an author has two names to choose from | keep both, add one line to both comments: "ms variant" / "timeval variant"; do not add a third | `php_pollfd_for`, `php_pollfd_for_ms`, `php_pollfd_for_yielding` is an existing family, extending it is right | c |
| `php_io_wait_yields()` | 13 files, 24 lines | Reads like a verb that does something, it is a predicate ("a handler is installed") | `php_io_wait_can_yield()` | php-src predicates are `is_`/`has_`/`can_`. Only worth doing in a sweep, not alone | c |
| `php_pollfd_for_yielding()` | 7 files | Fine; "yielding" is the right word | keep | Use "yield" as the single verb for "lets another request run" in all docs | - |
| `php_offload_run()` | 12 files, 28 lines | "offload" is an accepted term for "hand blocking work to a thread pool" (libuv, Tokio `spawn_blocking`) | keep | Short, searchable, and the doc already explains it | - |
| `php_offload_run_copy()` | 6 files | `_copy` names the mechanism, the meaning is "may be abandoned if the request is torn down" | keep; optional `php_offload_run_abandonable()` | Mechanism name is stable, contract is in the comment | c |
| `php_offload_set_max_threads()` | 6 files | Fine ("max", lazy start) | keep | Matches the directive proposed below (`max_helper_threads`) | - |
| `php_offload_fn` | `php_offload.h`, offload.c | Fine | keep | | - |
| `php_offload_flock()` | `mod_files.c`, `plain_wrapper.c`, offload.c, docs; 6 files | **Not an offload**: tries, pauses through the hook, tries again, no thread. `UPGRADING.INTERNALS` says `php_offload_run()` is "used for flock()", which is false | `php_flock_yielding()` | Same suffix as `php_pollfd_for_yielding`; says what it does for the caller | **B** |
| `php_offload_waitpid()` | `proc_open.c`, offload.c, docs; 4 files | Same | `php_waitpid_yielding()` | Same | **B** |
| `php_errno_is_would_block()` | `fastcgi.c`, 4 files | Lives in the "IO hook" block of `php_network.h`, unrelated to the hook; wrapped in `#ifndef PHP_WIN32` so Windows callers get nothing | move next to `php_socket_errno()`, define for Windows too (`WSAEWOULDBLOCK`), keep the name | It is a general errno predicate. `EAGAIN == EWOULDBLOCK` comment stays | c |
| `main/php_offload.h`, `main/offload.c` | 10 files include the header | After the flock/waitpid rename the file is only about helper threads, so the name is right. `offload.c` vs `php_request_context.c`: both patterns exist in `main/` (`network.c`, `php_variables.c`) | keep | | - |

### 1.2 Request state, context, reset

| Current name | Where used | Problem | Proposed | Why | Rank |
|---|---|---|---|---|---|
| `php_request_state_ops`, `php_request_state_register()`, `_count()`, `_get()` | 27 files | The registry. Name is right: it describes pieces of request state | keep | | - |
| `php_request_context`, `_create/_destroy/_suspend/_resume/_is_suspended/_set_idle` | `php_request_context.*`, fpm_worker.c, zend_test | Not a second concept: "state" is one registered piece, "context" is the container holding one copy of all of them. The header explains it once; docs also use "request context" for the whole feature and "context" for the fiber (`slot->context`), so the word is overloaded | keep; in docs use "request context" only for the C object | | c |
| `php_request_context_set_idle(enter, leave)` | fpm_worker.c, zend_test | `idle` is the SAPI hook, but in FPM the two functions are `fpm_worker_unbind` / `fpm_worker_leave_unbound` (verb forms do not match, and `fpm_worker_idle()` is a different function) | keep the API; FPM: `fpm_worker_enter_idle` / `fpm_worker_leave_idle` and rename the accept-idle callback | One word for "no request is running" | c |
| `php_request_reset(bool startup)` | 27 files | Boolean trap (`true` = record the boot state, `false` = undo a request). Also collides in reading with the existing `php_request_startup()` / `php_request_shutdown()` | `php_request_state_mark_baseline()` and `php_request_state_reset()` | Two verbs, no flag. "Baseline" is the word `fpm_worker.c` already uses (`fpm_worker.baseline`) | **B** |
| ops hook `void (*reset)(bool startup)` | every module with a reset, 24 files | Same trap, plus `php_request_reset_others_in_flight` is a hidden second parameter | `void (*reset)(php_request_reset_phase phase, bool others_running)` with `enum { PHP_REQUEST_RESET_BASELINE, PHP_REQUEST_RESET_END }`, or two hooks `baseline(void)` and `reset(bool others_running)` | A hook author sees both facts in the prototype; `EXTENSION-AUTHORS.md` then teaches no global | **B** |
| `php_request_reset_others_in_flight` (extern TLS bool) | 10 files, 17 lines | A global used as a parameter; TLS extern is rare in php-src and costs a lookup per read | remove (see the row above) | | C |
| `php_request_ini_restoring` (extern TLS bool) | session.c, request_context.* | Same pattern, but a real mode flag that session must read during ini restore | keep for now; a getter `php_request_ini_is_restoring()` if the global is removed above | | c |
| `php_request_ini_track/_restore/_forget` | fpm_worker.c, zend_test, 4 files | Three public calls whose order matters | become internal; see lifecycle row | | C |
| `php_request_shutdown_functions_isolate/_isolated/_run/_merge/_forget` | fpm_worker.c, zend_test, 4 files, 21 lines | Five public calls; `_forget` and `_merge` exist for fatal error paths | become internal; see lifecycle row | | C |
| *(new)* lifecycle wrapper | | A second SAPI has to repeat: begin = `ini_track` + `shutdown_functions_isolate`; end = `shutdown_functions_run` + `reset(false)` (+ `reset(true)` when others run) + `ini_restore`; boot done = `reset(true)`. `zend_test_request_context_probe` is a second copy of it | `php_worker_boot_done()`, `php_worker_request_begin()`, `php_worker_request_end(bool others_running)`, `php_worker_request_abort()` (the `_merge`/`_forget` paths) | Neutral prefix `php_worker_` (the word FrankenPHP uses too). Cuts 11 `PHPAPI` names to 4 and puts the ordering in one place that the conformance test exercises | **B** (design, not sed) |
| `PHP_REQUEST_STATE_SHARED` | 10 files | Good | keep | Flag names `PHP_REQUEST_STATE_*` match the struct | - |
| entry names `core.sapi`, `core.ini`, ..., `session`, `standard.ticks` | registry, `zend_test`, audit | Consistent, documented in the audit comment. A module with two entries uses `<module>.<part>` | keep | | - |
| `php_request_state_audit()`, `PHP_REQUEST_STATE_AUDIT` env var, `zend_test_request_context_audit()` | 4 files | The audit reads the registry, not a context | `zend_test_request_state_audit()` | Name matches what it walks | c |
| `php_output_globals_ptr()` | `main/output.c`, `php_output.h`, request_context.c | Not php-src style (`php_output_get_*`); exposes the whole struct "for one caller" | remove: let `output.c` register the `core.output` entry itself (as `spl` does for its own). If it stays: `php_output_get_globals()` | The registry's point is that an owner describes its own state | C |
| `php_dir_swap_default_dir()`, `php_dir_request_reset()` | `dir.c`, `basic_functions.c`, 3 files | `swap_*` (set, return previous) is fine and shared with the autoload API. `php_dir_request_reset(void)` has a different signature from every other `*_request_reset(bool)` | keep swap; make the reset static and call it from the `standard` entry | | c |
| `zend_autoload_snapshot_create/_restore/_free/_dup` + `zend_autoload_swap_class_loaders()` | `Zend/zend_autoload.*`, `php_spl.c`, 3 files | The snapshot is a bare `HashTable *` while `zend_ini_snapshot` is an opaque typedef; `swap_class_loaders` takes a snapshot but is not in the `snapshot_` family; `snapshot_restore` consumes its argument, `zend_ini_snapshot_restore` does not (const) | `typedef HashTable zend_autoload_snapshot;` and `zend_autoload_snapshot_swap()`; document "restore consumes" or make it not | One family, one shape for both snapshots | C |
| `zend_ini_snapshot_*` | `Zend/zend_ini.*` | Good | keep | | - |
| `zend_accel_restart_is_pending()`, `zend_accel_request_is_uncached()` and the `_cb` pointers in `Zend/zend.h` | fpm_worker.c | opcache-named hooks inside the engine header | keep, but they are not request-state API: say "callbacks set by opcache" at the declaration (they are) | | c |
| `php_io_*` vs `php_request_*` vs `php_worker_*` | | Three prefixes, three headers (`php_network.h`, `php_request_context.h`, new `php_worker.h`) | accept; each prefix is one job: waiting, state, lifecycle | | - |

Answer to "do two overlapping concepts remain?": no. State is what is registered,
context is where one suspended copy lives, reset is what a script that serves
many requests does at its boundaries. The overlap is only in the words, and in
the lifecycle functions that are spread over `php_request_ini_*`,
`php_request_shutdown_functions_*` and `php_request_reset*`.

### 1.3 Files and headers

| Item | Verdict |
|---|---|
| `main/php_offload.h` + `main/offload.c` | Keep. After the flock/waitpid rename the name is accurate. |
| `main/php_request_context.h` + `.c` | Keep; the header holds registry, context and (until the lifecycle wrapper lands) the reset functions. If `php_worker_*` is added, give it `main/php_worker.h` (SAPI-facing) and keep `php_request_context.h` for module authors. |
| `php_io_wait*` in `main/php_network.h` | Keep (needs `php_pollfd_for`); one-line pointer in `php_io.h`. |
| `php_pgsql_async.h` | Keep; `async` here means non-blocking libpq, which is the common meaning. |
| Licence header differs between `php_offload.h`/`php_io.h` (3.01) and `php_request_context.h` (BSD) | Make `php_offload.h` and `offload.c` match the current header. Not a naming matter, but reviewers see it. |

---

## 2. Userland

| Current | Problem | Proposed | Why | Rank |
|---|---|---|---|---|
| `fpm_handle_request(callable $handler): bool` (65 files: 10 outside tests, 55 tests) | FPM prefix on a SAPI-neutral idea. FrankenPHP has `frankenphp_handle_request(callable $handler): bool`. An application that loops on either name is tied to a SAPI | **`php_worker_handle_request(callable $handler): bool`**, registered by every SAPI that has a worker mode (FPM, and FrankenPHP next to its own name). Do not keep `fpm_handle_request` (not released) | `php_` is the prefix of SAPI-neutral functions (`php_sapi_name`, `php_uname`) and cannot collide with a userland `worker_*` function, which an unprefixed `worker_handle_request` could | **B** |
| (none) | No way for an app to know whether overlapping requests are possible, to choose a safe configuration | optional later: `php_worker_info(): array` with `mode` (`"classic"`, `"worker"`, `"async"`), `concurrency`. Not needed for the first release | The README tells authors to keep request data out of statics; the app should be able to assert it | c |
| `$_SERVER['FPM_WORKER']` (set at boot and per request) | FPM-named marker of "I am in a worker". Used by `worker-boot-once.phpt`. Redundant with `function_exists()` | keep for the tests, do not document; if kept: `PHP_WORKER` | | c |
| `zend_test_offload_sleep()` | Name follows the C API, which stays `offload` | keep | | - |
| `zend_test_request_context_registry()`, `_probe()`, `_audit()` | `registry` and `audit` read the registry, `probe` uses a context | `zend_test_request_state_registry()`, `zend_test_request_context_probe()`, `zend_test_request_state_audit()`; the test file `request_context_conformance.phpt` becomes `request_state_conformance.phpt` | Same split as the C API | c |

**What an application author writes to stay portable:**

```php
<?php
// worker.php: runs under PHP-FPM (pool: worker.script) and FrankenPHP (worker mode)
$app = boot();

$handle = function_exists('php_worker_handle_request')
    ? php_worker_handle_request(...)
    : frankenphp_handle_request(...);   // today's FrankenPHP name

while ($handle(static fn () => $app->handle(Request::createFromGlobals()))) {
    // between requests: $app->reset()
}
```

The author must also: never define functions, classes or constants at the top of
the request script; keep request data out of statics and shared singletons
(async mode); expect the loop to end on `false` (shutdown, `pm.max_requests`).
Until FrankenPHP registers the neutral name the `function_exists` branch is
needed; afterwards one line suffices.

---

## 3. Operator-facing

### 3.1 Directives

| Current | What the operator thinks | Problem | Proposed | Rank |
|---|---|---|---|---|
| `worker.script` | "the PHP file each child boots and loops in" | Good. In docs, "worker" must never mean the child process (the existing `catch_workers_output`, `fpm_worker_pool`) | keep | - |
| `worker.concurrency` | "requests one child runs at once" | Good, conventional (gunicorn, Node). The docs call the same thing "slots" in four files | keep; docs say "concurrent requests per child" and drop "slot" | c |
| `worker.offload_threads` | "how many extra threads may block for me" | "offload" is jargon, the docs themselves say "helper threads"; the value is a maximum started on first use (default 4, at most 64) | `worker.max_helper_threads` (like `pm.max_children`, `pm.max_requests`) | C |
| `worker.slice_warning_ms` | "tell me when a request holds up the others" | "slice" is scheduler jargon. The log line reads "a request ran for N ms without waiting, holding up M others", which is the operator's word | `worker.blocking_warning_ms` (BLOCKING-IO.md already says "what blocks"). Unit: every other time directive accepts `s/m/h/d`; there is no `ms` unit, so keep the `_ms` suffix | C |
| `worker.php` | | Not a directive. It appears only as the example file name in `README.md`, `MIGRATING.md`, `www.conf.in`: not stale, but an operator may read it as a directive. Use `worker-app.php` or `/var/www/app/public/worker.php` in examples | c |
| Documentation of directives | | `www.conf.in` documents only `worker.script`. `worker.concurrency`, `worker.offload_threads`, `worker.slice_warning_ms` exist only in `README.md`. `php-fpm.8.in` mentions none | document all four in `www.conf.in` with defaults, units and limits (concurrency capped at 1024, helper threads at 64) | **B** |
| Startup log (`fpm_conf.c`) | | Prints all four with the current names; follows the rename | | - |
| ini settings | | None added. `fiber.stack_size` (existing core ini) decides how many requests fit, but no doc says so | mention in the `worker.concurrency` text | c |

### 3.2 Log messages and status

| Message | Problem | Proposed |
|---|---|---|
| `"a request ran for %llu ms without waiting, holding up %d others: %s"` | Good, but has no `child %d,` prefix like the other messages and does not name the directive | `"child %d, a request ran for %llu ms without waiting and held up %d others (worker.blocking_warning_ms): %s"` |
| `"child %d, no stack for another request, answered it with 503"` | "stack" is the fiber stack, which an operator does not know; the cause is memory (or `fiber.stack_size`), not the concurrency limit | `"child %d, out of memory for another request (fiber stack), answered it with 503"` |
| `"worker: a request waits without letting others run (%s)"` (DEBUG) | the only message with a `worker:` prefix | `"child %d, ..."` or drop the prefix everywhere |
| `"worker script '%s' did not call fpm_handle_request()"` | follows the function rename | `... did not call php_worker_handle_request()` |
| `fpm_handle_request() can only be called by a worker script, see the "worker.script" pool directive` | good | follow the rename |
| Status page / scoreboard | No field was added. Under concurrency, "active processes" counts children, so the page under-reports load; no new name to judge, but nothing tells the operator how many requests a child holds | out of scope; if added, call the field `requests in flight` (the term docs use most), not "slots" |

### 3.3 Tier names

`classic` / `worker mode` / `async worker mode` (README table) are used in the
docs 18 / 18 / 13 times and in NEWS and UPGRADING. Keep them. "Async" can
mislead (application code stays synchronous, only waiting overlaps), so the
README must say so in the table row. Test names follow: `worker-*.phpt` (worker
mode, 24 files) and `worker-async-*.phpt` (32 files). Three tests break the
pattern by name only: `worker-outside-worker-mode.phpt` (fine),
`worker-opcache-restart-siblings.phpt` (fine), `worker-random.phpt` and
`worker-async-random.phpt` (a pair, fine). `worker-async-offload.phpt` and
`worker-async-flock-pool.phpt` and `worker-async-slice-warning.phpt` follow the
C names and directives, so they are renamed with them (the last one to
`worker-async-blocking-warning.phpt`).

---

## 4. FPM internals

| Current | Problem | Proposed | Rank |
|---|---|---|---|
| `fpm_worker.c/.h`, prefix `fpm_worker_` | Existing prefix: `fpm_worker_pool_*` and `fpm_worker_pool.c` are the pool of children. Two meanings of "worker" in one source tree | Leave. Only two symbols are exported (`fpm_worker_run`, `fpm_worker_unbound`). Say in a header comment: "worker = worker script; for the pool of children see fpm_worker_pool.h" | c |
| `fpm_async_*` (static, 68 lines) in the same file | prefix split is right (`fpm_worker_` lifecycle for both tiers, `fpm_async_` scheduler for concurrency above 1) but one 1,385-line file holds both | Done differently: the scheduler (queue, fibers, park and resume, the IO wait handler) moved to `main/php_scheduler.{c,h}` (`php_scheduler_*`, no `fpm_` in `main/`); `fpm_worker.c` keeps the lifecycle and the `fpm_async_*` callbacks the scheduler calls | c |
| `fpm_async_park()/unpark()` | Now thin wrappers over `php_request_context_suspend/resume`; "park" is a third word for suspend (REQUEST-CONTEXT.md, comments) | delete or `fpm_async_suspend`/`fpm_async_resume`; one word | c |
| `fpm_async_slot` fields `context` (the fiber), `ctx` (the request context), `resume_context`, `caller` | `context` vs `ctx` for two unrelated things | `fiber`, `request_ctx`, `fiber_resume`, `fiber_caller` (applied in `php_scheduler_slot`; FPM's own `fpm_async_slot` keeps only the FastCGI side) | C |
| `fpm_async_wait` | The IO wait handler | `fpm_async_io_wait` (shows it is `php_io_wait_handler`); now `php_scheduler_io_wait` | c |
| `fpm_async_check_slice`, `slice_start`, `fpm_php_worker_slice_warning()` | follow the directive | `fpm_async_check_blocking`, `blocking_start`, `fpm_php_worker_blocking_warning()`; struct `worker_slice_warning` -> `worker_blocking_warning` | C |
| `fpm_worker_unbound` (exported global) | "unbound" = no client request bound; clashes in meaning with the idle hook | `fpm_worker_idle` after the other `fpm_worker_idle()` is renamed (accept-idle callback `fpm_worker_accept_idle`) | c |
| `fpm_worker.counted`, `slot->counted` | same name, two levels | fine; comment already says | - |
| `fpm_main_init_request_info`, `_close_request_body`, `_swap_request_body_fd`, `_apply_error_header` | declared in `fpm_worker.h` "implemented in fpm_main.c"; `fpm_main.c` has no header, so they live in the wrong one | keep names; move the four prototypes into `fpm_php.h` | c |
| `fpm_php_worker_script()/_concurrency()/_terminate_timeout()/_slice_warning()` | `terminate_timeout` is "request_terminate_timeout enforced in the child", not the worker's | `fpm_php_worker_request_timeout()` | c |
| `fcgi_set_concurrent`, `fcgi_request_set_idle_hook`, `fcgi_request_defer_read`, `fcgi_read_accepted`, `fcgi_request_wait`, `fcgi_request_get_fd`, `fcgi_get_client_ip` | mix of `fcgi_request_*` (takes the request) and `fcgi_*`, as the existing file already does | leave; `fcgi_set_concurrent` is a process-wide flag, a comment says it | - |

---

## 5. Docs

### 5.1 Inconsistent terms

| Concept | Variants found | Use |
|---|---|---|
| second tier | "async worker mode" (13), "async mode" (9), "async worker" (7), "async FPM" (2), "async child" (2), "async" | **async worker mode**; "async" alone only after it is defined in the same file |
| first tier | "worker mode", "worker", "FPM worker" (BENCHMARKS) | **worker mode** |
| baseline | "classic" (18), "classic PHP-FPM", "classic FPM", "FPM classic" (BENCHMARKS), "classic mode" | **classic mode** in prose, "classic" in tables |
| several requests in one child | "in flight" (12), "overlapping" (11), "concurrent"/"concurrency", "interleaved" (2), "slots" (15) | **overlapping requests** for the situation, **concurrency** for the setting, **requests in flight** for the count; no "slot" outside the C |
| putting a request aside | "suspend" (9), "park" (6), "set aside" (several), "switch" | **suspend / resume** |
| thread for blocking calls | "helper thread" (8), "thread" (BLOCKING-IO table), "offload" (2), "pool" | **helper thread** in prose, `php_offload_*` for the functions; BLOCKING-IO "thread" column becomes "helper thread" |
| a registered piece of state | "state op" (EXTENSIONS: "per-slot via state op"), "state ops", "ops", "request state entry", "entry" | **request state entry** (C: `php_request_state_ops`) |
| the thing that waits | "IO wait hook", "IO hook", "the hook", "scheduler" | **IO wait hook**; file `IO-HOOK.md` keeps its name |
| a worker child | "worker", "child", "worker process" | **child**; "worker" only with "script" or "mode" |
| isolation wording | "isolated" (ISOLATION), "per-slot" (EXTENSIONS) | "isolated per request" |

### 5.2 Stale or contradictory text (fix with the renames)

- `EXTENSION-AUTHORS.md` teaches `php_request_reset_register()`, an ops struct
  `{size, save, restore}` and the global `php_request_reset_others_in_flight`.
  The real API is one `php_request_state_ops` with `name`, `description`,
  `size`, `suspend`, `resume`, `reset`, `flags`. Rewrite section 1 and 2 to the
  one-entry form.
- `RFC-SPLIT.md` lists `php_request_reset_register()` (gone), says "48
  `worker-*.phpt` tests" (there are 121 on the tip of `fpm-async`, 32 of them async) and puts
  `php_offload_run()` in the IO hook proposal while its flock/waitpid cousins
  are named `offload`.
- `REQUEST-CONTEXT.md` says "Status: design, not built" and describes
  `php_request_reset_register()` going away; the code exists. Turn it into the
  reference (rename `REQUEST-STATE.md`) or mark it built.
- `IO-HOOK.md` "The contract" says a runtime "sets `php_io_wait_handler`";
  "Writing a runtime" says `php_io_wait_set_handler()`.
- `UPGRADING.INTERNALS` says `php_offload_run()` is used for flock() and waitpid().
- `README.md` "Worker script" comment and `www.conf.in` both teach
  `fpm_handle_request()`; they change with the userland rename.
- `EXTENSIONS.md` vs `EXTENSION-AUTHORS.md`: two near-identical names for
  "review of bundled extensions" and "guide for authors". Rename `EXTENSIONS.md`
  to `EXTENSION-STATUS.md`; links in `README.md` and `RFC-SPLIT.md` change.
- Headings: three docs say "(async worker mode)" in the title, two say "worker
  mode and async worker mode". Use "Worker mode and async worker mode" only on
  the pages that cover both (README, EXTENSIONS, MIGRATING, THREAT-MODEL).

---

## 6. What to leave alone

- `php_io_wait*`, `php_pollfd_for_yielding`, `php_offload_run`, `_run_copy`,
  `_set_max_threads`, `php_offload.h`, `offload.c`: established, widely used
  (13 and 12 files), explained, and changing them would not make anything
  clearer once flock/waitpid have left the prefix.
- `php_request_state_*` and `php_request_context_*`, `PHP_REQUEST_STATE_SHARED`,
  entry names `core.*`: the vocabulary is right once the reset functions move.
- `worker.script`, `worker.concurrency`, "worker mode", "async worker mode",
  `worker-*.phpt`, `worker-async-*.phpt`: in NEWS, UPGRADING, 90 files; the
  README only has to say what "async" means.
- `fpm_worker_*` / `fpm_async_*` function prefixes: only two exported symbols.
- `fcgi_*` additions, `fpm_request_timing_*`, `fpm_main_*` names.
- `zend_ini_snapshot_*`, `php_dir_swap_default_dir`.
- `php_errno_is_would_block` name (only its place changes).

---

## 7. Recommended renames, in dependency order

"Files" counts exclude `NAMING.md`. Phases 4 to 7 touch `main/` or
`fpm_worker.c`: wait until the current refactor has landed.

| # | Phase | Old -> new | Files | Doc impact |
|---|---|---|---|---|
| 1 | docs only | stale API text (5.2); terms (5.1); document 4 directives in `www.conf.in`; `EXTENSIONS.md` -> `EXTENSION-STATUS.md` | `sapi/fpm/docs/*.md`, `sapi/fpm/www.conf.in` | none in NEWS/UPGRADING |
| 2 | ops callbacks | `<mod>_state_save` -> `<mod>_state_suspend`; `<mod>_state_restore` -> `<mod>_state_resume` (about 22 modules, 44 lines) | 16: date, filter, gmp, intl, json, libxml, mbstring, pcre, pgsql, random, session, soap, spl, standard (`basic_functions.c`), streams, + one more; then `EXTENSION-AUTHORS.md` | none |
| 3 | zend_test | `zend_test_request_context_registry` -> `zend_test_request_state_registry`; `zend_test_request_context_audit` -> `zend_test_request_state_audit`; test file `request_context_conformance.phpt` -> `request_state_conformance.phpt` | 5 + `EXTENSION-AUTHORS.md`; regenerate arginfo | none |
| 4 | flock/waitpid | `php_offload_flock` -> `php_flock_yielding` (6 files: `mod_files.c`, `plain_wrapper.c`, `offload.c`, `php_offload.h`, `IO-HOOK.md`, `EXTENSION-AUTHORS.md`); `php_offload_waitpid` -> `php_waitpid_yielding` (4 files: `proc_open.c`, `offload.c`, `php_offload.h`, `IO-HOOK.md`); test `worker-async-flock-pool.phpt` keeps its name | 10 | fix `UPGRADING.INTERNALS` text (it never named them) |
| 5 | autoload snapshot | `zend_autoload_swap_class_loaders` -> `zend_autoload_snapshot_swap`; add `typedef HashTable zend_autoload_snapshot` | 3: `zend_autoload.c/.h`, `php_spl.c` | none |
| 6 | operator names | `worker.offload_threads` -> `worker.max_helper_threads` (fields `worker_offload_threads` -> `worker_max_helper_threads`; `fpm_conf.c`, `fpm_conf.h`, `fpm_php.c`, `README.md`); `worker.slice_warning_ms` -> `worker.blocking_warning_ms` (fields `worker_slice_warning_ms`, `worker_slice_warning`, `fpm_php_worker_slice_warning`, `fpm_async_check_slice`; 6 files); test `worker-async-slice-warning.phpt` -> `worker-async-blocking-warning.phpt`; messages (3.2) | 9 | `README.md`, `www.conf.in`; **not** in NEWS/UPGRADING |
| 7 | userland function | `fpm_handle_request` -> `php_worker_handle_request` (stub, regenerate `fpm_main_arginfo.h`, `fpm_worker.c`, 55 tests, `README.md`, `MIGRATING.md`, `RFC-SPLIT.md`, `www.conf.in`, `reactphp-experiment/symfony-kernel-per-slot.php`) | 65 | **NEWS (1 line) and UPGRADING (2 lines)**; the function is registered by a SAPI, so declare it in the `fpm_main.stub.php` only for now |
| 8 | reset API | `php_request_reset(bool)` -> `php_request_state_mark_baseline()` and `php_request_state_reset()`; hook `reset(bool startup)` -> `reset(phase, others_running)`; remove `php_request_reset_others_in_flight`; `php_output_globals_ptr` removed (owner registers `core.output`) | 27 | **UPGRADING.INTERNALS** (the `php_request_reset()` sentence), `EXTENSION-AUTHORS.md` |
| 9 | lifecycle | add `php_worker_boot_done()`, `php_worker_request_begin()`, `php_worker_request_end(bool)`, `php_worker_request_abort()` in `main/php_worker.h`; make `php_request_ini_*` and `php_request_shutdown_functions_*` non-`PHPAPI`; `zend_test` probe and `fpm_worker.c` call the wrappers | `main/`, `fpm_worker.c`, `ext/zend_test/test.c` | **UPGRADING.INTERNALS** |
| 10 | optional sweep | `php_io_wait_yields` -> `php_io_wait_can_yield` (13 files), `fpm_worker_unbound` -> `fpm_worker_idle`, slot field renames, `fpm_async_park` removed | 13 + 4 | `UPGRADING.INTERNALS` for `php_io_wait_yields` |

### Compatibility: names that are already in NEWS / UPGRADING / UPGRADING.INTERNALS

- NEWS, UPGRADING: `worker.script`, `worker.concurrency`, `fpm_handle_request()`,
  "worker mode", "async worker mode" (kept, except the function in phase 7).
- UPGRADING.INTERNALS: `php_io_wait_handler`, `php_io_wait()`,
  `php_io_wait_yields()`, `php_pollfd_for_yielding()`, `php_io_wait_set_handler()`,
  `php_offload_run()`, `php_request_state_register()`, `php_request_state_ops`,
  `php_request_context_create/_suspend/_resume/_destroy`, `php_request_reset()`,
  `PHP_REQUEST_STATE_SHARED`. Phase 8 changes the `php_request_reset()` and
  hook sentence; phase 10 changes `php_io_wait_yields`.
- Not in any release note, free to rename: `worker.offload_threads`,
  `worker.slice_warning_ms`, `php_offload_flock`, `php_offload_waitpid`,
  `php_offload_run_copy`, `php_offload_set_max_threads`, every `zend_test_*`.

### Mechanical plan

All commands from the repo root, macOS `sed -i ''`, Linux `sed -i`. Order each
list so a longer name that contains a shorter one goes first. Review with
`git diff --stat` and `git grep` for the old string after each phase.

```sh
S() { git grep -l -F -- "$1" -- . ':!sapi/fpm/docs/NAMING.md' | xargs sed -i '' "s/$1/$2/g"; }

# 2: ops callbacks (word-bounded so php_request_ini_restore is not touched)
git grep -lE '_state_(save|restore)\b' -- ext main Zend | xargs sed -i '' -E \
  's/_state_save\b/_state_suspend/g; s/_state_restore\b/_state_resume/g'

# 3: zend_test (then regenerate: php build/gen_stub.php ext/zend_test/test.stub.php)
S zend_test_request_context_registry zend_test_request_state_registry
S zend_test_request_context_audit    zend_test_request_state_audit
git mv ext/zend_test/tests/request_context_conformance.phpt ext/zend_test/tests/request_state_conformance.phpt

# 4
S php_offload_flock   php_flock_yielding
S php_offload_waitpid php_waitpid_yielding

# 5
S zend_autoload_swap_class_loaders zend_autoload_snapshot_swap

# 6 (longest first; fields before accessors)
S fpm_php_worker_slice_warning fpm_php_worker_blocking_warning
S worker_slice_warning_ms      worker_blocking_warning_ms
S worker_slice_warning         worker_blocking_warning
S worker.slice_warning_ms      worker.blocking_warning_ms
S fpm_async_check_slice        fpm_async_check_blocking
S worker_offload_threads       worker_max_helper_threads
S worker.offload_threads       worker.max_helper_threads
git mv sapi/fpm/tests/worker-async-slice-warning.phpt sapi/fpm/tests/worker-async-blocking-warning.phpt

# 7: stub and arginfo by hand/generator, never by sed
S fpm_handle_request php_worker_handle_request   # skips nothing; arginfo regenerated afterwards
php build/gen_stub.php sapi/fpm/fpm/fpm_main.stub.php
```

Not sed-able: phase 8 and 9 (signature changes in about 24 hook functions, the
removal of the global, the lifecycle wrappers); the `bool startup` -> `phase`
rewrite needs the body of each hook read, since most do `if (startup) { ... }`.
Phase 1 and the log messages are prose edits. Slot field renames (phase 10) need
a compiler, not sed, because `context` and `ctx` occur elsewhere in the file.

### Risks

- **Concurrent edits.** Phases 4 to 9 touch `main/` and `fpm_worker.c`, which are
  being refactored; run them after that lands, one commit per phase, tests run
  after each (`sapi/fpm/tests/worker*`, `ext/zend_test/tests/request_state_conformance.phpt`).
- **Prefix substrings.** `php_offload_run` is a prefix of `php_offload_run_copy`
  (no rename planned, but do not add one without `-w`); `worker_slice_warning`
  is a substring of `worker_slice_warning_ms` and `fpm_php_worker_slice_warning`:
  keep the order above.
- **Generated files.** `*_arginfo.h` carry a hash of the stub and are marked
  binary in `.gitattributes`; always regenerate, never sed (phases 3 and 7).
- **Out-of-tree users.** `reactphp-experiment/` and the FrankenPHP prototype use
  `php_io_wait_handler`, `php_offload_*` and the park/unpark pattern; update the
  in-tree example in the same commit, tell the FrankenPHP port about phases 7 to 9.
- **Docs and tests embed names in strings** (55 phpt scripts call
  `fpm_handle_request`, `worker-boot-once.phpt` checks `FPM_WORKER`); the sed
  covers them, but expected output that prints a function name must be checked.
- **Phase 8/9 are API design**, not renaming. If the release cannot take them,
  take phase 8's enum and removal of the global (it is the part that appears in
  every extension author's code), and leave the lifecycle wrappers for later.

---

## Addendum: `worker.threads`

`worker.threads` follows the existing pool directive naming (`worker.` prefix, lower
case, one concept): `worker.script` is what runs, `worker.concurrency` is how many
requests overlap in one thread, `worker.threads` is how many PHP threads a child
runs. In docs "thread" always means a PHP thread of a child, never a helper thread
(`worker.max_helper_threads`, which the docs call helper threads) and "child" stays
the process. C names: `fpm_worker_run_threads()`, `fpm_php_worker_threads()`,
`fpm_request_thread_*` for the scoreboard side.
