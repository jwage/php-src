# Piece 2: Request state registry and worker lifecycle API

DRAFT. Not posted, not sent. Written 2026-12-13 from `topic/request-state`
(66 files, about +4,830/-4 against the merge base; `main/php_request_context.c` 880
lines, `main/php_request_context.h` 218, `main/php_worker.c` 231, `main/php_worker.h`
119, about 27 extension source files, 7 phpt files).

Tags: **[verified: where]** read at the named source (re-check before posting);
**[code]** true of the branch tip; **[test: name]** backed by a test in the branch;
**PENDING** not final. Claims about other projects that are not **[verified]** are not in
the body; see "Unverified, do not use".

## Kind of proposal

An RFC is recommended, to be posted after piece 1 has been discussed. It is C API only,
but it changes about 27 bundled extensions and fixes the way a SAPI sets requests aside,
which reviewers of earlier concurrency proposals asked to see specified before anything
else [verified: concerns ranked in the review of the True Async threads, 2025-11 to
2026-07, kept in the working notes]. The voting section below assumes an RFC. The same
text works as a pull request description if maintainers prefer that.

The registry does not depend on piece 1. It can be proposed alone; its first consumer
is piece 3, and its in-tree consumer today is `ext/zend_test`.

# PHP RFC: A registry for per-request state, and a lifecycle API for SAPIs that serve several requests per script

* Version: 0.1
* Date: <YYYY-MM-DD>
* Author: <real name>
* Status: Draft
* First Published at: https://wiki.php.net/rfc/<slug>
* Implementation: <PR URL>
* Discussion thread / Voting thread: <added when known>

## Introduction

PHP keeps request state in many places: superglobals, headers, output buffers, ini
changes, error and exception handlers, shutdown functions, and the module globals of
extensions. A SAPI that runs one script for many requests (a worker), or runs several
requests in one process at once, has to reset or move that state between requests. Today
each SAPI does this by hand and every extension that keeps state silently depends on
`RSHUTDOWN` running per request.

This RFC adds a registry. Each piece of request state is described once, by core or by an
extension, with the functions that suspend it, resume it and reset it. A SAPI then calls
four functions and does not need to know what the state is:

```c
ctx = php_request_context_create();   /* once per request that can be in flight, after startup */
php_request_context_suspend(ctx);     /* the running request moves into ctx */
/* ... run something else ... */
php_request_context_resume(ctx);      /* and comes back */
php_request_context_destroy(ctx);
```

and, for a script that serves many requests, the lifecycle calls in `main/php_worker.h`
(`php_worker_boot_done()`, `php_worker_request_begin()`, `..._end()`, `..._cleanup()`,
`..._abort()`).

An extension adopts it in MINIT:

```c
static const php_request_state_ops my_ops = {
    .name = "my_ext", .description = "the last error of my_function()",
    .size = sizeof(my_state), .suspend = my_suspend, .resume = my_resume,
    .reset = my_reset,
    .scope = PHP_REQUEST_STATE_SCOPE_CONTEXT,   /* required */
};
PHP_MINIT_FUNCTION(my_ext) { php_request_state_register(&my_ops); return SUCCESS; }
```

Who is affected: SAPI and extension authors. Who is not: every user of PHP-CLI, FPM in its
classic mode, CGI, Apache and embed that does not call the context functions. No PHP
function, class, constant, syntax or INI entry is added.

### Motivation

- Without a registry the list of "what must be reset" lives in each SAPI's source and goes
  stale. In the review of the bundled extensions kept with this work, 21 of 68 needed a
  change for worker mode (state that outlives a request, blocking IO, or both) and 19 more
  work with a stated limit; the review is by reading, and only the extensions with a test
  named in it were exercised [code: `notes/EXTENSION-STATUS.md`, counted 2026-12-13].
- A shared kernel object in a framework while requests overlap makes requests see each
  other: in the measurement kept with the notes, 0 of 300 requests saw their own request
  with one shared kernel and 300 of 300 with one kernel per request. That is application
  state, which this RFC does not touch; it is why the non-goals below are explicit.
- A registry makes "forgotten" visible. Each entry is tested, and a debug-build audit
  lists loaded modules that have an `RSHUTDOWN` and no entry [test:
  `ext/zend_test/tests/request_state_conformance.phpt`].

### Non-goals

- No new userland async or concurrency API.
- No isolation of application state (static properties, singletons, constants, globals
  set by user code). State that is shared by design is registered as shared and listed.
- No preemption, no scheduler in this RFC (piece 3 of the plan: `03-worker-scheduler.md`).
- No change for a SAPI that does not use it.

## Proposal

### Entries

`php_request_state_ops` has `name`, `description`, `size`, `suspend`, `resume`, `reset`,
`flags` and `scope` (`main/php_request_context.h`, with the contract per field).

- `suspend(state)` moves the running request's values into `state` and leaves the module as
  a request that has done nothing yet would find it. `resume(state)` drops what the module
  holds and takes over the saved state. Both are cheap and do not allocate persistent
  memory.
- `reset(phase, others_running)` is what `RSHUTDOWN` does for a request.
  `PHP_REQUEST_RESET_BASELINE` records the state a script set up while booting;
  `PHP_REQUEST_RESET_END` drops what a request changed. `others_running` is true when other
  requests are still in flight and what they share must be left alone.
- `PHP_REQUEST_STATE_SHARED` marks state shared on purpose (opcache, persistent
  connections, `$_ENV`, the locale); such an entry has no size, suspend or resume.
- `scope` is required: `..._SCOPE_REQUEST` for state the whole request shares,
  `..._SCOPE_CONTEXT` for state one flow of execution owns. It is reported only and changes
  no behaviour. An entry without it is an `E_CORE_ERROR` at startup in every build
  [test: `request_state_scope_required.phpt`].
- Core registers its entries first (`core.sapi`, `core.output`, `core.ini`, `core.handlers`,
  `core.shutdown_functions`, `core.superglobals`, `core.request`, `core.last_error` and the
  shared `core.env`, `core.statics`, `core.persistent`), then `streams`, then extensions in
  MINIT order. `resume` and the baseline run in that order, `suspend` and the end reset in
  the opposite order; the order and its reasons are commented in
  `php_request_context.c`.

### Contexts and the idle state

A context belongs to the thread that created it (ZTS) and is only suspended and resumed
there. `php_request_context_set_idle(enter, leave)` lets a SAPI say what "no request is
running" means; `enter` runs at the end of every suspend, `leave` at the start of every
resume, and `php_request_context_enter_idle()` / `_leave_idle()` run them by hand
[test: `request_idle_pair.phpt`].

### Worker lifecycle (`main/php_worker.h`)

`php_worker_boot_done()` records the baseline once the script has booted. For each request
the SAPI calls `php_worker_request_begin()`, `php_worker_import_superglobals()`, runs the
handler, then `php_worker_request_end(others_running)` and
`php_worker_request_cleanup()`; `php_worker_request_abort()` is for a script that ends in
the middle of a request. `php_worker_release_superglobals()` drops request data so that
destructors of what it held run now [test: `request_release_superglobals.phpt`]. A
`php_worker_counter` implements a `max_requests` limit. Nothing in it knows about FastCGI,
fibers or a process manager.

### Extensions with entries

date, filter, gettext, gmp, intl, json, libxml, mbstring (and its regex state), mysqli,
odbc, opcache (shared), openssl, pcre, pdo_dblib, pgsql, phar, posix, random, session,
snmp, soap, sockets, spl, standard (assert, environment, request, script_info, syslog,
ticks), tidy, zlib; the poll backends are registered as shared. Per-extension reset
behaviour with a test of its own: mbstring regex options, phar, snmp
[test: `request_state_reset_mbregex.phpt`, `request_state_reset_phar.phpt`,
`request_state_reset_snmp.phpt`]. All entries are exercised by the conformance test; the
entries whose extension was not available in the test build (libodbc, snmp, pdo_dblib)
are probed only where the extension is loaded **PENDING: list per build**.

### Examples

See the snippet above, and `ext/zend_test/test.c` (`zend_test_request_context_probe()`),
which suspends a request, runs a second one and resumes the first.

### Design decisions and rejected alternatives

| Alternative | Why not |
|---|---|
| Each SAPI keeps its own park/unpark code | Duplicates the list of state; new extensions are found to be missing by a bug report |
| Separate registrations for reset and for suspend/resume | Two places to forget; merged into one entry |
| Per-coroutine storage keyed by an id (as the Scheduler ABI proposal has) | Solves a different layer: it moves values the extension chooses to put there; it does not capture the core's own state or module globals. How the two meet is open issue 2 |
| `scope` that changes behaviour | Not needed today; kept as a classification so that a later layer does not have to re-audit every module. Documented as report-only |

### Naming

`php_request_*` and `php_worker_*` follow the `php_` prefix of `main/`. NAMING in the
working notes records the alternatives considered. <Decision pending: ask on internals
before posting.>

## Backward Incompatible Changes

- Userland: none. A SAPI that never calls the context functions behaves as before. **PENDING:**
  unused-path benchmark (see Performance).
- C API: new symbols only. Extension authors are not required to register anything; an
  extension that keeps request state and does not register is not isolated in a SAPI that
  uses the registry. `php_request_state_register()` must be called from MINIT; a module
  registered later (for example through `dl()`) is not isolated, because a context is sized
  when it is created.

## Proposed PHP Version(s)

The next minor (8.7 at the time of writing). No claim for any earlier version.

## Unaffected PHP Versions

Released versions are unaffected. The change is source-compatible for extensions built
against the current ABI except for the ZEND_MODULE_API_NO bump that any new struct member
in `main/` would bring [unverified: check whether the module API number changes].

## RFC Impact

### To the Ecosystem

None for userland. Static analysers and IDEs see no new symbol.

### To Existing Extensions

About 27 extension source files change (list above, about 4,000 added lines in total
counting the registry, its tests and the extension entries). Maintainer review per
extension is needed: the entry for an extension is small and local, but only its
maintainer knows whether a state that looks per request is. Third-party extensions are not
reviewed; one that keeps state in globals needs an entry to be safe in a worker.

### To SAPIs

None unless a SAPI uses the API. CLI, CGI, Apache, embed, phpdbg and cli-server are inert.
FPM is the first consumer (piece 3).

### To Opcache and JIT

The opcache entry is `shared`. Opcache's own restart logic is not changed here; piece 3
documents how a long-running script cooperates with a pending restart. JIT: no
interaction expected, not tested **PENDING**.

### Platforms and build modes

Built and tested on Linux aarch64, NTS and ZTS (including the ZTS thread-local boot state
of `spl`). No OS calls in the new files; `php_request_context.c` and `php_worker.c` are in
`win32/build/config.w32`. macOS, BSD and Windows: not built. Only `spl` was checked for
thread-local boot state; the other entries with boot state are not all checked
(**open issue 3**).

### Performance

- Unused path: **PENDING** (planned: `Zend/bench.php`, `micro_bench.php`, a Symfony page,
  NTS and ZTS, alternating runs). The unused cost is the registration in MINIT and one
  startup/shutdown call; nothing runs per request unless a SAPI calls it.
- Used path: the save and restore is a loop over the registry per switch.
  **PENDING:** per-switch cost not measured.

### Security and threat model

The registry reduces leaks between requests of one process; it does not make overlapping
requests of different tenants safe. In a process that serves several requests at once, one
request can use all the CPU, exhaust `memory_limit` for the others, or crash everyone
(see `04-fpm-worker-mode.md`, threat model). The registry is not a security boundary.

### Maintenance burden

New files: about 1,450 lines. Future core or extension changes that add request state must
add an entry; the conformance test and the debug audit make a missing one visible.

## Open Issues

1. Whether `reset` should align with request lifecycle hooks proposed elsewhere
   [unverified: a lifecycle-hook proposal for worker SAPIs exists outside php-src; not read].
2. Relation to per-coroutine storage in the Scheduler ABI [verified: RFC draft and PR 22561,
   2026-12-12]. Not designed.
3. Thread-local boot state: only `spl` was checked; entries that record a baseline must be
   `ZEND_TLS` under ZTS.
4. Entries marked shared that a SAPI might want isolated (locale, umask, environment).
5. A userland `Fiber` created by a request and the garbage collector's destructor calls
   while another request is set aside: not tested.
6. `core.sapi` and `core.request` are probed with a response code only; headers, request
   body and exit status are covered by the FPM tests of piece 3.

## Future Scope

A layer that gives a context inside a request its own state (coroutines) can use `scope`
to decide what to switch. Not proposed.

## Voting Choices

Primary: "Add the request state registry and worker lifecycle API to PHP 8.7 as specified
in this RFC?" Yes/No/Abstain, 2/3 majority. No secondary votes unless naming is contested
before the vote; if so, wording is fixed before the vote opens.

## Patches and Tests

Branch `topic/request-state` <PR URL>. Tests: `request_state_conformance.phpt` (one case per
entry; fails for an entry without a case and lists modules with `RSHUTDOWN` and no entry),
`request_state_scope_required.phpt`, `request_idle_pair.phpt`,
`request_release_superglobals.phpt`, `request_state_reset_{mbregex,phar,snmp}.phpt`.
Results of these on the branch alone: **PENDING** (last full run was on the integrated
tree: no failures in them). CI matrix: **PENDING**.

## References

Scheduler ABI RFC and PR 22561 [verified]; True Async RFC page and threads [verified]; the
working notes (`notes/rfc-material/REQUEST-CONTEXT.md`, `ISOLATION.md`, `EXTENSION-STATUS.md`).

## Rejected Features

None yet.

## Changelog

0.1 draft.

---

## Prior discussion and how this differs

- **Scheduler ABI RFC (php-src PR 22561).** Adds engine notification points so an extension
  can register a scheduler, including a per-coroutine storage; no new PHP symbols
  [verified: RFC draft v0.9 and the PR, 2026-12-12]. This RFC does not register a scheduler
  and does not use that ABI. It describes the state of a request, which a scheduler built
  on either mechanism has to move. Whether a scheduler on the ABI could use the registry is
  open.
- **True Async RFC.** Canceled [verified]. Objections in those threads that apply here:
  changing globals while a request is suspended is a compatibility problem, and a list of
  what is process-global (autoloaders, handlers, ini, statics, connections) was asked for
  [verified: threads 2025-11 to 2026-01 as read for the working notes]. This RFC's answer is
  the registry plus the list of shared entries, and a worker mode that is opt-in per pool.
  It does not claim that state changes during suspension are acceptable for code that has
  not opted in.
- **A SAPI can swap per-request globals around a fiber switch** and the engine needs only
  a before/after hook, as one participant suggested [verified: externals thread
  2025-03-07 as summarised in the working notes]. This RFC is that swap, written once.
- **Polling API.** Unrelated layer.

## Unverified, do not use

- That FrankenPHP's worker SAPI lifecycle hooks proposal has a particular shape or status
  [unverified].
- That any named framework passes its own tests in a worker with this registry
  [unverified: only the measurement above and the FPM tests exist].
- Module API number impact (see "Unaffected PHP Versions") [unverified].
