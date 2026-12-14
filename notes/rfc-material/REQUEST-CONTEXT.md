# Design: one place that moves a request in and out of the process

> **Status 2026-12-14.** This document was written for the earlier IO hook design (`php_io_wait()` with a `poll()`-shaped handler, claimed by name, abort through `zend_bailout()`). The IO layer has since been rebuilt on the API of php/php-src pull request 23997 (typed operations, `php_io_run()`, a provider). Function names, signatures, the ownership rule and the cancellation rule below are out of date and have not been rewritten; see `README.md` ("Old names and new") and `BRANCHES.md`. Parts about request state, the scheduler's behaviour and FPM worker mode are unchanged. The earlier design is kept on the `archive/own-hook-*` branches.

Status: built (`main/php_request_context.{c,h}`, `main/php_worker.{c,h}`,
`main/php_scheduler.{c,h}`).
It replaced the hand-written park/unpark in `sapi/fpm/fpm/fpm_worker.c` with one
API in `main/` that any SAPI can use. Works on NTS and ZTS builds alike; it does
not depend on thread-local storage. The text below is the design; what differs
in the code is in "As built".

## Problem

Setting a request aside while another one runs in the same process needs every
piece of request state moved. Today that is split three ways:

1. core globals saved by hand in the SAPI (`sapi_globals`, output globals,
   superglobals, `PG(http_globals)`, handlers, ini changes, shutdown
   functions, error/connection fields): `fpm_async_suspend()/resume()`;
2. module state ops registered with `php_request_state_register()` (session,
   date, json, libxml, pcre, pgsql, random, filter, soap);
3. modules that only register a request-end reset hook and so are **not**
   isolated while requests overlap (spl autoloaders, mbstring, stream
   wrappers and default context, intl, gmp, cwd, `error_get_last`).

A second SAPI would copy 1, and every new module has to find out that 2
exists. The review found the leaks in 3 and in the order of operations inside
1 (ini restored after `headers_sent` was brought back).

## Proposal

A request context object owned by `main/`, and one registration table for
everything that belongs in it.

```c
typedef struct _php_request_context php_request_context;

PHPAPI php_request_context *php_request_context_create(void);
PHPAPI void php_request_context_destroy(php_request_context *ctx);

/* The running request moves into ctx. The process is left as if no request
 * had started. */
PHPAPI void php_request_context_suspend(php_request_context *ctx);
/* ctx becomes the running request. Nothing else may be running. */
PHPAPI void php_request_context_resume(php_request_context *ctx);
```

A SAPI no longer knows what request state is. It calls suspend before it runs
another request and resume to come back. FPM keeps its own bookkeeping (slots,
fibers, fcgi requests); FrankenPHP keeps its own (Go side, queues).

### Registration

One table, one shape, in dependency order, for core and modules alike:

```c
typedef struct {
	const char *name;          /* for diagnostics and the audit */
	size_t size;
	void (*suspend)(void *state);   /* save, leave the module idle */
	void (*resume)(const void *state);
	void (*reset)(bool startup);    /* the request-end reset hook, merged in */
	unsigned flags;            /* PHP_REQUEST_STATE_SHARED when deliberately shared */
} php_request_state_ops;
```

Core registers its own entries first (`sapi_globals`, output, superglobals and
`http_globals`, error/exception handlers, shutdown functions, ini changes,
last error, connection status, cwd), in the order that matters: ini goes back
while the session module is idle and before `headers_sent` is restored. The
order is declared once, with a comment per dependency, instead of being
implied by the sequence of statements in one SAPI.

The separate `php_request_reset_register()` goes away: a module that has
request state has one entry with `suspend`, `resume` and `reset`.

### Things that are shared on purpose

`$_ENV`, static properties and class constants, opcache, persistent
connections and the process-wide environment are shared between requests by
design. They are listed with `PHP_REQUEST_STATE_SHARED` and documented as such,
so the audit below can tell "forgotten" from "chosen".

## Scope

Every registry entry also says whose state it is, `php_request_state_ops.scope`:

- `PHP_REQUEST_STATE_SCOPE_REQUEST`: the state belongs to the whole request
  (headers and response code, `$_GET` and the other superglobals, the session,
  autoloaders). Every flow of execution inside the request shares it.
- `PHP_REQUEST_STATE_SCOPE_CONTEXT`: the state is what one flow of execution
  owns (the output buffer stack, error and exception handlers, ini values a
  flow set, "last error" and static result buffers such as the one
  `gethostbyname()` fills). A flow could keep its own copy.

Why the field exists: a layer that runs several execution contexts inside one
request (coroutines, for example) would have to know which state to switch when
it changes context and which to leave alone. The registry is the one place that
lists all request state, so the answer is recorded there, once per entry, instead
of being rediscovered later by reading every module. Today nothing reads it
except the audit (`PHP_REQUEST_STATE_AUDIT=1` prints it, and
`zend_test_request_state_registry()` returns it), the conformance test and the
generated table in `ISOLATION.md`. It changes no behaviour, and it is not a
promise of a userland API: it is a classification that keeps the information
from being lost.

The value is required. Zero is `PHP_REQUEST_STATE_SCOPE_UNSET`, which
`php_request_state_register()` refuses: an entry whose scope is UNSET (or out
of range) is a fatal error (`E_CORE_ERROR`, "Request state "<name>" has no
scope") when its module starts, in every build, not only in a debug build
(test: `zend_test/tests/request_state_scope_required.phpt`). So a new entry
cannot silently mean one scope or the other. Each entry has a one-line reason next to its `.scope`.
Where an entry mixes both (`standard.request` holds the process wide working
directory and a flow-like default `opendir()` handle), the entry is classified by
what dominates and the comment says so.

## Keeping modules honest

The failure mode is a module that keeps request state and registers nothing.
Three checks, none of them clever:

1. **Conformance test per entry.** A `zend_test` helper
   (`zend_test_request_context_probe()`) suspends, runs a callback that sets
   something in the module, resumes, and checks the module is back to what it
   had. One phpt table covers every registered module, so a new entry without
   a test is visible in review.
2. **Audit of module globals.** At build time, list the module globals struct
   fields that look like request state (those reset in RSHUTDOWN) against the
   registered entries. Report modules with an RSHUTDOWN reset and no entry;
   this is a warning in a debug build, not a failure.
3. **Documented per-module status** in `ISOLATION.md`, generated from the
   registry (`name`, flags) so the doc cannot claim more than the code does.

## Fit with other SAPIs

- FPM async: the scheduler is `main/php_scheduler.c` (see "The scheduler");
  `fpm_worker.c` keeps the accept loop and the slot's FPM data; the scheduler's
  slot holds one `php_request_context *`.
- FrankenPHP: one context per request in flight per thread. The port's own
  copy of park/unpark (`frankenphp_async.c`) is replaced by the same calls.
- An embedder (ReactPHP-style server on the CLI/embed SAPI): can use it too,
  because suspend/resume do not depend on FPM.

## Cost and risk

- Same work as now at runtime; the save/restore is a loop over a table.
- Changes `php_request_state_register()`'s signature (not yet released). The
  merged `reset` hook touches every module that registers a reset today.
- The hard part is not the API but the entries still missing for modules that
  keep state (the review's list). Those are needed with or without this
  refactor.

## As built

Differences from the design above, and the API as it ships.

- The ops struct also has `description` (one line, for the generated table) and
  `flags`; `reset` is a member of the entry, `php_request_reset_register()` is gone.
- `php_request_context_set_idle(enter, leave)`: what "no request is running" means
  for the SAPI (for FPM, a fresh output layer and `sapi_activate()` with no client).
  `enter` runs at the end of suspend, `leave` at the start of resume.
- Core entries (`core.sapi`, `core.output`, `core.ini`, `core.handlers`,
  `core.shutdown_functions`, `core.superglobals`, `core.request`,
  `core.last_error`, and the shared `core.env`, `core.statics`, `core.persistent`)
  are registered first, in the order commented in `php_request_context.c`. Then
  `streams`, then the modules in MINIT order. `resume` and the baseline reset
  (`php_request_state_mark_baseline()`) run in that order, `suspend` and the end
  reset (`php_request_state_reset()`) backwards.
- A SHARED entry has no size, suspend or resume, and may have a reset. Its reset
  hook checks `others_running` itself.
- The audit is `php_request_state_audit()` (debug builds also print it at startup
  when `PHP_REQUEST_STATE_AUDIT` is set in the environment) and
  `zend_test_request_state_audit()`. The conformance test is
  `ext/zend_test/tests/request_state_conformance.phpt`; the generated table is
  `sapi/fpm/docs/isolation-table.php`.
- `main/php_worker.h` is what a SAPI that serves many requests with one script
  needs around a request, with no FastCGI and no fibers in it:
  `php_worker_boot_done()`, `php_worker_request_begin()`,
  `php_worker_import_superglobals()`, `php_worker_request_complete()`,
  `php_worker_request_end(others_running)`, `php_worker_request_cleanup()` and
  `php_worker_request_abort()`, then `php_worker_take_exception()`,
  `php_worker_report_late_exception()`, `php_worker_ran_out_of_memory()` and
  `php_worker_counter` for `max_requests`. All are `PHPAPI`, declared in headers
  that are installed with `main/`. The ini and shutdown-function bookkeeping they
  call (`php_request_ini_*`, `php_request_shutdown_functions_*`) is internal and
  not exported. `php_request_state_mark_baseline()` and `php_request_state_reset()`
  are the two halves of the old `php_request_reset(bool)`; the reset hook is
  `reset(phase, others_running)`. `core.output` is described by `output.c`
  itself (`php_output_state_ops`), so no output globals accessor is exported.

## Porting a SAPI

What the FrankenPHP prototype (`frankenphp_async.c`) does by hand, and what it
calls instead. Nothing in that repository was changed by this work.

| In `frankenphp_async.c` | Replace with |
|---|---|
| `fa_slot.sapi`, `.output`, `.superglobals`, `.http_globals`, `.module_state`, `.handlers`, `.ini_current`, `.shutdown_functions`, `.connection_status`, `.header_is_being_sent`, `.exit_status` | one `php_request_context *ctx` per slot, from `php_request_context_create()` after startup (one per request in flight, per PHP thread) |
| `fa_sapi_globals()`, `fa_output_globals()` | nothing: the `core.sapi` and `core.output` entries |
| `fa_park()` (everything but `frankenphp_env_save()` and `fa_unbind()`) | `php_request_context_suspend(slot->ctx)` |
| `fa_unpark()` (everything but `fa_leave_unbound()` and `frankenphp_env_save`'s counterpart) | `php_request_context_resume(slot->ctx)` |
| `fa_unbind()`, `fa_leave_unbound()` | the idle hooks: `php_request_context_set_idle(fa_unbind, fa_leave_unbound)` once at startup; do not call them from park/unpark any more |
| `fa_park_ini()`, `fa_unpark_ini()`, `fa.ini_before`, `fa_restore_ini_values()` | `php_worker_request_begin()` before the request's configuration, `php_worker_request_cleanup()` when it is over; suspend and resume do the rest |
| `fa.boot_shutdown_functions`, `shutdown_functions_swapped`, `fa_run_shutdown_functions()` | `php_worker_request_begin()` at the start, `php_worker_request_end()` at the end (it runs them) |
| `fa_capture_handlers()`, `fa_restore_handlers()`, `fa_install_boot_handlers()`, `fa.boot_handlers` | nothing: `php_worker_boot_done()` records the boot handlers, `core.handlers` puts them back |
| `php_request_state_save()` / `_restore()` / `_size()` and `module_state` | nothing: the context owns the buffer |
| the `others_in_flight` dance around the reset in `fa_end_request()` | `php_worker_request_end(fa.others_in_flight)` |
| `fa_take_exception()`, late exception, out of memory | `php_worker_take_exception()`, `php_worker_report_late_exception()`, `php_worker_ran_out_of_memory()` |
| `fa_release_superglobals()`, importing the superglobals | `php_worker_release_superglobals()`, `php_worker_import_superglobals()` |
| the request counter and `max_requests` | `php_worker_counter` |
| `fa_slot` array, the fiber per request, the run queue, `fa_io_wait()` and its poll set, the `max_execution_time` slice, `fa_abort()` | `php_scheduler_init()`, `php_scheduler_handle_request()`, `php_scheduler_abort()` with `php_scheduler_io_wait` as the handler; or keep the prototype's own loop and use only the rows above |
| how a request reaches a thread and how it ends on the Go side | the `accept`, `bind`, `read_request` and `finish` callbacks of `php_scheduler_ops`, if the port uses the scheduler |
| `frankenphp_env_save()` / the sandboxed env, the Go side, queues, the fiber | stays in FrankenPHP |

A SAPI that uses the scheduler supplies `php_scheduler_ops` (see "The scheduler");
one that has its own loop only needs the context and `php_worker_*` rows. The rest of the contract: call `php_worker_boot_done()` once after the worker
script has booted (a request that ends while others are in flight records the
baseline again, `php_worker_request_end()` does it); install the IO wait handler once with
`php_io_wait_set_handler()` before the PHP threads start, and make it find the
calling thread's scheduler itself (IO-HOOK.md); under ZTS a context is only
suspended and resumed by the thread that created it.

## The scheduler

`main/php_scheduler.{c,h}` is the run queue that sits on top of the context API:
the fibers of the requests of one PHP thread, parking a request on descriptors or
a deadline and resuming it, the handler behind `php_io_wait_set_handler()`
(`php_scheduler_io_wait()`), `max_execution_time` per slice, the response flush in
the request's own fiber, the unwind of the requests still in flight when the script
ends, and the warning for a request that runs without waiting. It does not know
FastCGI, a process manager or a scoreboard. A SAPI gives it a
`php_scheduler_ops` (declared and documented in the header) and calls three
functions:

```c
php_scheduler_init(&ops, concurrency, process_wide_handler);  /* once per thread, idempotent */
php_scheduler_handle_request(&fcc);   /* the loop: returns true when a request completed,
                                         false when draining with nothing in flight */
php_scheduler_abort();                /* the script ends: unwind what is still in flight */
```

What the SAPI supplies, as callbacks:

| Callback | What it does |
|---|---|
| `slot_init(index)` | creates the SAPI's record for a slot (FPM: a `fcgi_request` and its bookkeeping) |
| `is_draining()`, `drained()`, `has_pending()` | the SAPI wants no new requests; what to do when nothing is left; a request taken from a client but not read yet |
| `poll_new(fds, draining)`, `accept(ready)`, `poll_failed()`, `tick(now)` | how requests arrive: descriptors to poll while a slot is free, take one into a free slot, the SAPI's own timers |
| `terminate_timeout()`, `expired(data, seconds)` | `request_terminate_timeout` for one request |
| `bind(data)`, `bind_failed(data)`, `started(data)` | a request becomes the running one; no fiber stack for it; it is in flight |
| `read_request(data)` | in the fiber: read the request (a slow client gives way to the others) |
| `suspend(data)`, `resume(data)` | the SAPI's own per-request state that is not in the registry, around the context's suspend and resume |
| `finish(data, others_in_flight)` | in the main context: response, logs, state back, return to the idle state |
| `script_unsafe()` | do not reuse the script once the requests in flight are done |
| `blocking_limit_ms()`, `blocking_warning()`, `wait_not_yielding()` | the blocking warning and the "a wait could not give way" notice |

Per thread: every variable of the scheduler is `ZEND_TLS`, so with `worker.threads`
each PHP thread creates its own scheduler and loops over its own slots. The one
process wide thing is the IO wait handler, a single pointer: install
`php_scheduler_io_wait` once before the threads start and pass
`process_wide_handler = true`; it finds the calling thread's scheduler through the
thread local. Without threads the scheduler installs it while its loop runs.
`php_request_context_set_idle()` stays the SAPI's, as the idle state (what "no
request is running" means) is the SAPI's to define.

FPM's side is the `fpm_async_*` functions in `fpm_worker.c`: the listening socket,
the free slots' idle connections, the 5 second limit for a silent connection,
`pm.max_requests`, the scoreboard, the access log and the 503 for a request that
got no fiber stack.

## Rules for SAPI authors and module authors

What the headers say in one line each, with the reasons. These come from porting
FrankenPHP to the API (see "Porting a SAPI").

**Registering state (modules).**

- Call `php_request_state_register()` from MINIT, never later. A context is sized
  by the registry at `php_request_context_create()`; suspending or resuming a
  context made before a later registration asserts (debug builds) and would read
  past its buffer (release builds). A SAPI therefore creates its contexts after
  startup, and a module loaded afterwards with `dl()` is not isolated.
- Registering the same `php_request_state_ops` pointer twice is a no-op, so an
  MINIT that runs once per thread under ZTS is harmless. Two different structs
  with the same name are two entries.
- The registry is process wide and read only once the engine has started, so all
  threads share it. The state itself is per thread: `suspend` and `resume` read
  and write the calling thread's globals, and a context is only suspended and
  resumed by the thread that created it. An entry must not keep a pointer to a
  thread's globals in its saved state beyond a suspend/resume pair.
- The boot state an entry records in `reset(PHP_REQUEST_RESET_BASELINE, ...)` is
  per thread too (`ZEND_TLS`, as `spl` does). It is replaced by the next baseline
  and consumed by the next `PHP_REQUEST_RESET_END`; a module that keeps one must
  also free it in its own RSHUTDOWN, because a script that ends in the middle of a
  request (`php_worker_request_abort()`) never runs a final END reset. Not every
  module was checked for this, only `spl`; see ISOLATION.md for the status of the
  others.
- There is no hook for "the first request of a fresh context", and none is needed:
  a request starts from the state the process is in (the baseline), and its
  context is empty until the first `suspend` fills it. `resume` is only ever called
  on a suspended context (asserted in debug builds), so no entry sees a zeroed one.

**`php_worker_boot_done()` (SAPI).**

- Call it once per thread, after the worker script has booted (everything the
  script set up outside the request handler: autoloaders, handlers, shutdown
  functions, ini changes) and before the first request is bound.
- The thread must be inside the engine's one long request, i.e. after
  `php_request_startup()` of the script request and before its shutdown. It does
  not need a bound client request, and must not be called from inside one: the
  baseline would contain that request's superglobals and headers.
- Run it under `zend_try`. It calls the `BASELINE` reset of every entry, and some
  of them can end in a fatal error (a session save handler that fails to
  initialise, say); FPM turns that into a restart of the script rather than
  letting it unwind the requests in flight.
- After a request that ends while others are in flight, `php_worker_request_end(true)`
  records the baseline again, because the state those others hold changed it. The
  SAPI does not call `boot_done` for that.

**Entering and leaving the idle state (SAPI).** `php_request_context_set_idle(enter,
leave)` registers the two functions once. `enter` runs at the end of every suspend
and `leave` at the start of every resume, so a SAPI does not repeat that bookkeeping
around each call. A SAPI that needs the same transition at other points (when it
accepts a request into a slot, for instance, or when a request is dropped before it
was read) has no public way to run it; FPM calls its own `fpm_worker_enter_idle()`
and `fpm_worker_leave_idle()` directly. A public
`php_request_context_enter_idle()` / `php_request_context_leave_idle()` pair is
proposed to `topic/request-state` (handoff patch), which owns `php_request_context.c`.

**Releasing the superglobals (SAPI).** `php_worker_release_superglobals()` empties
`$_GET`, `$_POST`, `$_COOKIE`, `$_FILES`, `$_REQUEST` and removes `$_SESSION`, so the
destructors of what they held run now. It does not touch `$_SERVER`, because
`$_SERVER` is rebuilt for each request and a SAPI may keep a reference in it
(`php_worker_import_superglobals()` replaces it). A destructor that runs while the
arrays are emptied can store a new value in one of them; the function makes a
single pass, so a SAPI that must see none left calls it again until
`$_GET` etc. are empty (FrankenPHP loops). The handoff proposes a return value
for that.

## Portability

What was checked by reading, not by building: only Linux (aarch64, NTS and ZTS) and
the code paths FPM uses are built and tested.

| Piece | Linux | macOS / BSD | Windows |
|---|---|---|---|
| `main/php_request_context.c`, `php_worker.c` | built, tested | no OS calls; `ZEND_TLS` and `pecalloc` only. Not built | no OS calls; in `win32/build/config.w32`. Not built |
| `main/php_scheduler.c` | built, tested (NTS and ZTS) | uses `zend_hrtime()` for the clock (mach on macOS), `poll()` through `php_poll2()`, fibers (`zend_fibers`), `ZEND_TLS`. No atomics, no `clock_gettime()`, no pthread calls. Not built | the IO wait hook it sits on is `#ifndef PHP_WIN32` in `php_network.h`, so the file and the header now compile to nothing there. It was listed in `config.w32` and would not have compiled. FPM does not exist on Windows, so nothing is lost |
| `main/offload.c` (hook) | built, tested | `pthread`, `poll`, `pipe`, `waitpid`: portable, `kqueue` is not used. Not built | stubs that call the function inline (`php_offload_run`, `php_flock_yielding`); `php_waitpid_yielding` has no stub, which is fine as long as no Windows code calls it |
| FPM (`fpm_worker.c`, `fastcgi.c`) | built, tested | `MSG_NOSIGNAL` is guarded (commit "do not rely on MSG_NOSIGNAL"), `clock_gettime(CLOCK_MONOTONIC)` exists on macOS 10.12+. `accept()` on a non-blocking listen socket that an other child also polls: the behaviour of the busy loop on BSD kqueue is untested | not built (no FPM) |
| `epoll`/`EPOLLEXCLUSIVE` | not used (see FAQ) | | |

`php_poll2()` is `poll()` where the platform has it and an emulation on top of
`select()` where it does not; the scheduler passes it a `struct pollfd` array, so
a platform whose `php_pollfd` is not `struct pollfd` would need a conversion. None
of the supported POSIX platforms is like that.

## What did not work

- The first version of this work kept the loop in `fpm_worker.c` (`fpm_async_handle_request()`:
  accept a request into a free slot, start a fiber, switch on a wait, finish,
  expire) because it was entangled with fibers, FastCGI reads and the scoreboard.
  It is now split along that line: the fibers, the queue and the wake logic are
  `php_scheduler.c`; accepting, the slot's FastCGI data and ending a request are
  callbacks FPM supplies. What is neutral and not about fibers is in `php_worker.h`.
- The audit cannot know whether a module's `RSHUTDOWN` state is request state a
  script can observe: it reports `mysqlnd`, `pdo_mysql`, `Phar`, `posix` and
  `zend_test` for the build tested, and the conformance test lists them as looked
  at, with a reason each.
- `core.sapi` and `core.request` (connection status, exit status) are probed with
  a response code only; headers, the request body and exit status are covered by
  the FPM worker tests, not by the probe, which has no client. `filter`, `soap`
  and `pgsql` entries are covered there too (they need a request, a call in
  progress or a server).
- ISOLATION.md used to say the options of `mb_ereg*` are reset when a request ends
  with no others in flight. Nothing does that (the module has no `RSHUTDOWN`), so
  the document now says they are shared and never put back.
- A boot handler copy can go stale when a request is interrupted; this is kept
  as it was, so behaviour stays identical.
