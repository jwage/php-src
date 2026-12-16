/*
   +----------------------------------------------------------------------+
   | Copyright © The PHP Group and Contributors.                          |
   +----------------------------------------------------------------------+
   | This source file is subject to the Modified BSD License that is      |
   | bundled with this package in the file LICENSE, and is available      |
   | through the World Wide Web at <https://www.php.net/license/>.        |
   |                                                                      |
   | SPDX-License-Identifier: BSD-3-Clause                                |
   +----------------------------------------------------------------------+
 */

#ifndef PHP_REQUEST_CONTEXT_H
#define PHP_REQUEST_CONTEXT_H

#include "zend.h"

BEGIN_EXTERN_C()

/*
 * The request context: one place that moves a request in and out of the
 * process.
 *
 * A SAPI that runs several requests in one process (fibers, coroutines, an
 * event loop) sets one aside while another runs. It does not need to know what
 * request state is:
 *
 *   ctx = php_request_context_create();   once per request that can be in flight
 *   php_request_context_suspend(ctx);     the running request moves into ctx
 *   ... run something else ...
 *   php_request_context_resume(ctx);      and comes back
 *   php_request_context_destroy(ctx);
 *
 * Everything that is request state is described by one entry in one registry,
 * for the core and for extensions alike (php_request_state_register()). The
 * context does not depend on thread-local storage or on how the SAPI switches
 * stacks: it copies values. A context belongs to the thread (ZTS) that
 * created it and is only suspended and resumed there.
 */

typedef struct _php_request_context php_request_context;

/* The state is registered, and documented, but not switched: it is shared by
 * the requests of a process on purpose ($_ENV, statics, opcache, persistent
 * connections, the locale ...). Such an entry has no size and no suspend or
 * resume. It may have a reset hook. */
#define PHP_REQUEST_STATE_SHARED (1u << 0)

typedef enum {
	/* the script has booted: record what it set up */
	PHP_REQUEST_RESET_BASELINE,
	/* a request ended: drop what it changed */
	PHP_REQUEST_RESET_END
} php_request_reset_phase;

/* Which owner the state of an entry would have if a request ran as several
 * execution contexts (coroutines, fibers) of its own. Nothing reads it to
 * decide behaviour today: the audit and the conformance test report it, so
 * that a layer that gives a context its own state later knows what to switch
 * per context and what stays with the request. Zero is no answer on purpose: an
 * entry that does not choose is refused at registration. */
typedef enum {
	/* not classified: refused by php_request_state_register() */
	PHP_REQUEST_STATE_SCOPE_UNSET = 0,
	/* the state belongs to the whole request and every context of it shares it:
	 * headers and response code, $_GET and the other superglobals, the session,
	 * the request's own locale, autoloaders, last-error records of the request */
	PHP_REQUEST_STATE_SCOPE_REQUEST,
	/* the state is what one flow of execution owns, so a context could keep it
	 * separately: output buffer stack, error and exception handlers, ini values
	 * set by a flow, static result buffers such as gethostbyname() or a module's
	 * "last error" of the call just made */
	PHP_REQUEST_STATE_SCOPE_CONTEXT,
	PHP_REQUEST_STATE_SCOPE_COUNT
} php_request_state_scope;

/* "request" or "context" ("unset" for an entry that was not classified) */
PHPAPI const char *php_request_state_scope_name(php_request_state_scope scope);

typedef struct _php_request_state_ops {
	/* short stable name for diagnostics and the audit, e.g. "session", "core.ini" */
	const char *name;
	/* what it covers, one line, for diagnostics and the audit */
	const char *description;
	/* bytes needed to keep the state of one suspended request; 0 if the entry
	 * has no suspend and resume */
	size_t size;
	/* moves the state of the running request into state and leaves the module
	 * as it is for a request that has not done anything yet. Must be cheap and
	 * must not allocate persistent memory; it may call the allocator for the
	 * fresh state */
	void (*suspend)(void *state);
	/* drops what the module holds and takes over the state of the request that
	 * was suspended into state */
	void (*resume)(const void *state);
	/* the request-end reset hook, and the recording of the boot state, see
	 * php_request_state_reset() and php_request_state_mark_baseline().
	 * phase says which; others_running is true when other requests of the
	 * process are still in flight (do not touch what they share). Optional */
	void (*reset)(php_request_reset_phase phase, bool others_running);
	/* PHP_REQUEST_STATE_* */
	unsigned int flags;
	/* who would own the state in a request made of several contexts; required
	 * (not PHP_REQUEST_STATE_SCOPE_UNSET), reported only, see above */
	php_request_state_scope scope;
} php_request_state_ops;

/* Registers one piece of request state. Core entries are registered by the
 * engine in the order given in php_request_context.c; extensions register in
 * MINIT, so they come after. The order is the order of resume() and of
 * php_request_state_mark_baseline(); suspend() and php_request_state_reset()
 * run the other way round, so that what depends on something else is undone
 * first. The ops must outlive the
 * process. Registering the same ops twice is ignored. Registering is refused,
 * with a warning, from a module loaded with dl() (its ops are unloaded with
 * it) and once php_request_context_create() was called (the contexts are sized
 * for the registry as it was). */
PHPAPI void php_request_state_register(const php_request_state_ops *ops);

/* The registry, in order, for tools: tests and the audit. */
PHPAPI unsigned int php_request_state_count(void);
PHPAPI const php_request_state_ops *php_request_state_get(unsigned int index);

/* The request context ------------------------------------------------------ */

/* After every extension has registered its state (i.e. after startup). */
PHPAPI php_request_context *php_request_context_create(void);
/* A suspended context must be resumed (or its request ended) first. */
PHPAPI void php_request_context_destroy(php_request_context *ctx);

/* The running request moves into ctx and the process is left as if no request
 * had started: every extension entry that is not shared holds the state of a
 * request that has not done anything. The exceptions are "core.sapi" and
 * "core.output", which only move SG() and OG() out: what is in them is the
 * suspended request's (its header list, request info, output handlers) until
 * the idle hook of the SAPI, which runs next, puts them in the state of no
 * request. A SAPI that runs another request while this one is set aside
 * must therefore set the idle hooks. */
PHPAPI void php_request_context_suspend(php_request_context *ctx);
/* The idle hook of the SAPI runs, then ctx becomes the running request. No
 * other request may be running: it was suspended before. */
PHPAPI void php_request_context_resume(php_request_context *ctx);
PHPAPI bool php_request_context_is_suspended(const php_request_context *ctx);

/* What a SAPI does between its requests: the engine part of "no request is
 * running" that is specific to the SAPI (for FPM, the output layer and
 * sapi_activate() with no client). enter runs at the end of suspend(), leave
 * at the start of resume(). enter must make SG() and OG() those of a request
 * that has not started, without freeing what the suspended request owns (the
 * context holds it); leave releases what was produced meanwhile. Both are
 * optional for a SAPI that runs nothing between a suspend() and the resume()
 * of the same request; one that does needs them. Process wide, and not
 * synchronised: set them once, before requests run on more than one thread. */
PHPAPI void php_request_context_set_idle(void (*enter)(void), void (*leave)(void));
/* Run the hooks of php_request_context_set_idle() by hand: for a SAPI that puts the
 * thread into, or takes it out of, the state between two requests at a point that
 * is not a suspend or resume (a connection accepted into a slot, a request dropped
 * before it was read). No-ops until the hooks are set. suspend and resume call
 * them, so do not call these around those. */
PHPAPI void php_request_context_enter_idle(void);
PHPAPI void php_request_context_leave_idle(void);

/* Resets ------------------------------------------------------------------- */

/* A script that serves several requests (a worker) records what it set up
 * while booting, and every request ends by dropping what it changed.
 * others_running: other requests of the process are set aside or running, so
 * what they share is not the ending request's to reset. A fatal error in
 * php_request_state_mark_baseline() unwinds to the caller;
 * php_request_state_reset() may be called without a baseline. */
/* Records the boot state: every request starts from it. Entries run in
 * registration order. */
PHPAPI void php_request_state_mark_baseline(bool others_running);
/* The running request ends: its changes are dropped. Entries run in the
 * reverse order, as a request shutdown does.
 * A fatal error (or a timeout) in a hook, for example a destructor or a user
 * session handler that it runs, does not unwind to the caller: the hooks after
 * it still run and FAILURE is returned. Then the module state is not what
 * the next request expects (a hook stopped half way, CG(unclean_shutdown) is
 * set) and the SAPI must not serve another request with this script: it ends
 * the script and starts it again, like it does for a fatal error in the
 * request itself. */
PHPAPI zend_result php_request_state_reset(bool others_running);
/* For a reset hook of state that belongs to the whole process, not to the
 * thread: the umask, the locale, the environment, the text domain, the syslog
 * identity, the options of a client library. Returns whether that state must
 * be left alone because other requests run (or may run) on it: others_running
 * says it for the requests of this thread, and under ZTS other threads run
 * their own requests at any time, so the answer is always yes. So a request
 * that changes such a setting in a ZTS build changes it for good, and a hook
 * that gets true here records nothing in the baseline phase either: the
 * baseline never has to read the state back (umask() cannot be read without
 * setting it, for every thread, for a moment). */
static zend_always_inline bool php_request_state_process_is_shared(bool others_running)
{
#ifdef ZTS
	return true;
#else
	return others_running;
#endif
}

/* Whether a request's own ini values are being put back: they were valid when
 * it set them, so settings that ini_set() refuses (session.save_handler=user)
 * are accepted. A function, not a variable: a thread-local variable cannot be
 * exported from a DLL on Windows. */
PHPAPI bool php_request_ini_is_restoring(void);

/* Per request bookkeeping that php_worker.h (php_worker_request_begin() and
 * the others) calls. Not part of the API: not exported, not for SAPIs or
 * extensions. The state they keep is moved by the "core.*" entries. ----------- */

/* The directives the request changes are recorded from here, so that they can
 * be put back when it ends or is suspended. Call before the request's
 * configuration is applied (before sapi_activate()). */
void php_request_ini_track(void);
/* Undoes what the request changed, and stops recording. */
zend_result php_request_ini_restore(void);
/* Stops recording without touching the directives. */
void php_request_ini_forget(void);

/* The JIT superglobals ($_REQUEST) are built when a script first uses them,
 * which for a handler compiled while the script booted is before any request.
 * What a thread has built is remembered (never forgotten, the table is small and
 * fixed) so that php_worker_import_superglobals() builds exactly those for a
 * request that starts when the symbol table does not hold them, which is the
 * case while another request is set aside: suspend() removes them. */
#define PHP_REQUEST_JIT_GLOBALS_MAX 8
void php_request_jit_global_built(zend_string *name);
bool php_request_jit_global_was_built(const zend_string *name);

/* register_shutdown_function(): the functions registered while the script
 * booted are set aside, the request registers its own. */
void php_request_shutdown_functions_isolate(void);
bool php_request_shutdown_functions_isolated(void);
/* Runs the request's functions and puts the boot ones back. */
void php_request_shutdown_functions_run(void);
/* The request was interrupted: the boot functions go in front of the
 * request's, so the engine shutdown runs all of them. */
void php_request_shutdown_functions_merge(void);
/* Forgets that the functions were set aside, without moving anything. */
void php_request_shutdown_functions_forget(void);

/* The audit ---------------------------------------------------------------- */

/* Calls report() for every loaded module that has an RSHUTDOWN (so something
 * it resets when a request ends) and no entry in the registry. An entry
 * belongs to a module when its name is the module's name, or starts with it
 * and a dot ("session", "standard.ticks"); the case and a leading "Zend " do
 * not count. A module on the list either has state that a SAPI which serves
 * several requests per script does not handle, or has nothing per request
 * that needs it: somebody has to look. Run at startup of a debug build when
 * PHP_REQUEST_STATE_AUDIT is set in the environment. */
PHPAPI void php_request_state_audit(void (*report)(const char *module, void *arg), void *arg);

/* Internal, not exported. The entry of the output layer, defined by output.c
 * and registered by php_request_context_startup() in its place among the core
 * entries. */
extern const php_request_state_ops php_output_state_ops;

/* Internal, not exported. The superglobals that belong to a request, in the
 * order they are released: php_request_context.c moves them when a request is set
 * aside, php_worker.c empties them when it ends. $_ENV is shared. */
extern const char *const php_request_superglobal_names[];
#define PHP_REQUEST_SUPERGLOBAL_COUNT 7

/* Engine startup and shutdown, called from main.c */
void php_request_context_startup(void);
/* From php_request_shutdown(), before the modules shut down: forgets what a
 * baseline recorded and no request ended. */
void php_request_context_request_shutdown(void);
#if ZEND_DEBUG
void php_request_state_audit_at_startup(void);
#endif
void php_request_context_shutdown(void);

END_EXTERN_C()

#endif /* PHP_REQUEST_CONTEXT_H */
