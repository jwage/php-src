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

/*
 * Worker mode.
 *
 * A pool with "worker.script" set runs that script once per child process. The
 * script boots the application and then calls fpm_handle_request() in a loop,
 * so the booted state stays in memory. A child still serves one request at a
 * time.
 *
 * The whole life of the worker script is one PHP request as far as the engine
 * is concerned. fpm_handle_request() resets the per request part of the state
 * around every FastCGI request.
 *
 * Between requests the SAPI and the output layer are kept activated but
 * "unbound": header() and echo are harmless and nothing reaches a client.
 */

#include "fpm_config.h"

#include "php.h"
#include "php_main.h"
#include "php_variables.h"
#include "php_ini.h"
#include "SAPI.h"
#include "zend_exceptions.h"
#include "zend_smart_str.h"
#include "ext/standard/basic_functions.h"
#include "php_output.h"
#include "php_network.h"
#ifdef HAVE_PHP_SESSION
# include "ext/session/php_session.h"
#endif
#include "zend_fibers.h"
#include <fcntl.h>

#include "fastcgi.h"

#include "fpm.h"
#include "fpm_php.h"
#include "fpm_request.h"
#include "fpm_log.h"
#include "fpm_status.h"
#include "fpm_stdio.h"
#include "fpm_worker.h"
#include "zlog.h"

bool fpm_worker_unbound = false;

static struct {
	fcgi_request *request;
	int max_requests;
	int requests;
	/* the child has to exit */
	bool stop;
	/* the worker script has to be restarted */
	bool restart;
	/* it is restarted to let opcache restart */
	bool opcache_restart;
	bool pending_at_boot;
	int requests_at_boot;
	/* the running script called fpm_handle_request() */
	bool ready;
	bool in_request;
	bool counted;
	/* other requests are suspended, so leave module state alone */
	bool others_in_flight;
	/* the state of a request that has not done anything is recorded, see php_request_reset() */
	bool baseline;
	/* shutdown functions registered while booting, set aside during a request */
	HashTable *boot_shutdown_functions;
	bool shutdown_functions_swapped;
	/* the directives changed before the request, with their values */
	HashTable ini_before;
	bool has_ini_before;
} fpm_worker;

static void fpm_worker_ini_value_dtor(zval *value)
{
	if (Z_TYPE_P(value) == IS_STRING) {
		zend_string_release(Z_STR_P(value));
	}
}

/* Remembers what is changed before the request starts. */
static void fpm_worker_snapshot_ini(void)
{
	zend_string *name;
	zend_ini_entry *entry;

	zend_hash_init(&fpm_worker.ini_before, 0, NULL, fpm_worker_ini_value_dtor, 0);
	fpm_worker.has_ini_before = true;

	if (!EG(modified_ini_directives)) {
		return;
	}

	ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(EG(modified_ini_directives), name, entry) {
		zval value;

		if (entry->value) {
			ZVAL_STR_COPY(&value, entry->value);
		} else {
			ZVAL_NULL(&value);
		}
		zend_hash_add_new(&fpm_worker.ini_before, name, &value);
	} ZEND_HASH_FOREACH_END();
}

static void fpm_worker_forget_ini(void)
{
	if (fpm_worker.has_ini_before) {
		zend_hash_destroy(&fpm_worker.ini_before);
		fpm_worker.has_ini_before = false;
	}
}

static bool fpm_worker_ini_is_unchanged(zval *before, zend_ini_entry *entry)
{
	if (Z_TYPE_P(before) != IS_STRING) {
		return !entry->value;
	}

	return entry->value && zend_string_equals(Z_STR_P(before), entry->value);
}

/* Undoes every change of the request, whether it was made by ini_set(),
 * ini_restore(), .user.ini or a [HOST=] or [PATH=] section. Changes made while
 * booting stay. */
static void fpm_worker_restore_ini_values(void)
{
	HashTable changed;
	zend_string *name;
	zend_ini_entry *entry;
	zval *before;

	if (!fpm_worker.has_ini_before) {
		return;
	}

	/* restoring changes the table of modified directives, so collect first */
	zend_hash_init(&changed, 0, NULL, NULL, 0);

	if (EG(modified_ini_directives)) {
		ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(EG(modified_ini_directives), name, entry) {
			if (!zend_hash_exists(&fpm_worker.ini_before, name)) {
				zend_hash_add_empty_element(&changed, name);
			}
		} ZEND_HASH_FOREACH_END();
	}

	/* what the script set while booting, which ini_restore() may have undone */
	ZEND_HASH_MAP_FOREACH_STR_KEY_VAL(&fpm_worker.ini_before, name, before) {
		entry = zend_hash_find_ptr(EG(ini_directives), name);
		if (entry && !fpm_worker_ini_is_unchanged(before, entry)) {
			zend_hash_add_empty_element(&changed, name);
		}
	} ZEND_HASH_FOREACH_END();

	ZEND_HASH_MAP_FOREACH_STR_KEY(&changed, name) {
		before = zend_hash_find(&fpm_worker.ini_before, name);

		/* the deactivate stage allows to loosen open_basedir again */
		zend_try {
			if (before && Z_TYPE_P(before) == IS_STRING) {
				zend_alter_ini_entry_ex(name, Z_STR_P(before), PHP_INI_SYSTEM,
					PHP_INI_STAGE_DEACTIVATE, /* force_change */ true);
			} else {
				zend_restore_ini_entry(name, PHP_INI_STAGE_DEACTIVATE);
			}
		} zend_end_try();
	} ZEND_HASH_FOREACH_END();

	zend_hash_destroy(&changed);
}

static void fpm_worker_restore_ini(void)
{
	fpm_worker_restore_ini_values();
	fpm_worker_forget_ini();
}

/* Enters the state between two requests. */
static void fpm_worker_unbind(void)
{
	void *server_context = SG(server_context);

	fpm_worker_unbound = true;

	php_output_activate();

	/* No client: keep sapi_activate() from reading a body or cookies. */
	SG(server_context) = NULL;
	SG(request_info).request_method = NULL;
	SG(request_info).query_string = NULL;
	SG(request_info).request_uri = NULL;
	SG(request_info).content_type = NULL;
	SG(request_info).content_length = 0;
	SG(request_info).cookie_data = NULL;
	/* a suspended request keeps its script, which is not looked up for nobody */
	SG(request_info).path_translated = NULL;
	sapi_activate();
	SG(request_info).no_headers = 1;
	SG(server_context) = server_context;
}

/* Leaves it, dropping whatever was produced while unbound. */
static void fpm_worker_leave_unbound(void)
{
	zend_try {
		php_output_end_all();
	} zend_end_try();
	php_output_deactivate();

	/* sapi_started is not set while unbound, so this does not touch the socket */
	SG(sapi_started) = 0;
	SG(request_info).no_headers = 1;
	sapi_deactivate();

	fpm_worker_unbound = false;
}

/* Resets request scoped state, then reads the request into it. */
static void fpm_worker_bind(void)
{
	EG(exit_status) = 0;
	SG(sapi_headers).http_response_code = 200;

	fpm_main_init_request_info(fpm_worker.request);
	/* the script the web server asked for is not executed, so it may not exist */
	SG(sapi_headers).http_response_code = 200;

	fpm_request_info();

	zend_try {
		php_output_activate();

		PG(header_is_being_sent) = 0;
		PG(connection_status) = PHP_CONNECTION_NORMAL;

		/* this also applies the configuration of the request's host and directory */
		fpm_worker_snapshot_ini();
		sapi_activate();

		if (PG(max_input_time) == -1) {
			zend_set_timeout(EG(timeout_seconds), 1);
		} else {
			zend_set_timeout(PG(max_input_time), 1);
		}

		if (PG(expose_php)) {
			sapi_add_header(SAPI_PHP_VERSION_HEADER, sizeof(SAPI_PHP_VERSION_HEADER) - 1, 1);
		}

		if (PG(output_handler)) {
			zval oh;

			ZVAL_STR(&oh, zend_string_dup(PG(output_handler), false));
			php_output_start_user(&oh, 0, PHP_OUTPUT_HANDLER_STDFLAGS);
			zval_ptr_dtor(&oh);
		} else if (PG(output_buffering)) {
			php_output_start_user(NULL, PG(output_buffering) > 1 ? PG(output_buffering) : 0, PHP_OUTPUT_HANDLER_STDFLAGS);
		} else if (PG(implicit_flush)) {
			php_output_set_implicit_flush(1);
		}
	} zend_end_try();

	SG(sapi_started) = 1;
}

/* $_GET, $_POST, $_COOKIE, $_FILES and $_SERVER are rebuilt from the new
 * request. $_ENV is left alone: applications fill it while booting. */
static void fpm_worker_import_superglobals(void)
{
	zend_auto_global *auto_global;

	zval_ptr_dtor_nogc(&PG(http_globals)[TRACK_VARS_FILES]);
	ZVAL_UNDEF(&PG(http_globals)[TRACK_VARS_FILES]);

	ZEND_HASH_MAP_FOREACH_PTR(CG(auto_globals), auto_global) {
		if (zend_string_equals(auto_global->name, ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_ENV))
				|| !auto_global->auto_global_callback) {
			continue;
		}

		/* $_REQUEST is only built on demand, unless something already used it */
		if (auto_global->jit
				&& !zend_string_equals(auto_global->name, ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_SERVER))
				&& !zend_hash_exists(&EG(symbol_table), auto_global->name)) {
			auto_global->armed = 1;
			continue;
		}

		auto_global->armed = auto_global->auto_global_callback(auto_global->name);
	} ZEND_HASH_FOREACH_END();
}

/* Drops the request data, so destructors of objects held by it run now. */
static void fpm_worker_release_superglobals(void)
{
	static const char *const names[] = {"_GET", "_POST", "_COOKIE", "_FILES", "_REQUEST", "_SESSION"};

	for (size_t i = 0; i < sizeof(names) / sizeof(names[0]); i++) {
		zval *value = zend_hash_str_find(&EG(symbol_table), names[i], strlen(names[i]));

		if (!value) {
			continue;
		}

		if (!strcmp(names[i], "_SESSION")) {
			zend_hash_str_del(&EG(symbol_table), names[i], strlen(names[i]));
			continue;
		}

		ZVAL_DEREF(value);

		zval garbage;
		ZVAL_COPY_VALUE(&garbage, value);
		ZVAL_EMPTY_ARRAY(value);
		zval_ptr_dtor(&garbage);
	}
}

static void fpm_worker_swap_shutdown_functions(void)
{
	fpm_worker.boot_shutdown_functions = BG(user_shutdown_function_names);
	BG(user_shutdown_function_names) = NULL;
	fpm_worker.shutdown_functions_swapped = true;
}

static void fpm_worker_run_shutdown_functions(void)
{
	php_call_shutdown_functions();
	php_free_shutdown_functions();

	BG(user_shutdown_function_names) = fpm_worker.boot_shutdown_functions;
	fpm_worker.shutdown_functions_swapped = false;
}

/* Puts the functions registered while booting back in front of those of the
 * interrupted request, so the engine shutdown runs all of them in order. */
static void fpm_worker_merge_shutdown_functions(void)
{
	HashTable *boot = fpm_worker.boot_shutdown_functions;
	HashTable *request = BG(user_shutdown_function_names);
	zend_string *key;
	zval *entry;

	if (!fpm_worker.shutdown_functions_swapped) {
		return;
	}
	fpm_worker.shutdown_functions_swapped = false;

	if (!boot) {
		return;
	}

	if (request) {
		ZEND_HASH_FOREACH_STR_KEY_VAL(request, key, entry) {
			if (key) {
				zend_hash_add(boot, key, entry);
			} else {
				zend_hash_next_index_insert(boot, entry);
			}
		} ZEND_HASH_FOREACH_END();

		/* the entries belong to "boot" now */
		request->pDestructor = NULL;
		zend_hash_destroy(request);
		FREE_HASHTABLE(request);
	}

	BG(user_shutdown_function_names) = boot;
}

static void fpm_worker_count_request(void)
{
	if (fpm_worker.counted) {
		return;
	}
	fpm_worker.counted = true;
	fpm_worker.requests++;

	if (fpm_worker.max_requests && fpm_worker.requests >= fpm_worker.max_requests) {
		fpm_worker.stop = true;
		fcgi_request_set_keep(fpm_worker.request, 0);
	}
}

/* Deals with what a part of the request left in EG(exception): exit() ends
 * just that part, anything else is returned to the caller. */
static zend_object *fpm_worker_take_exception(void)
{
	if (!EG(exception)) {
		return NULL;
	}

	if (!zend_is_unwind_exit(EG(exception)) && !zend_is_graceful_exit(EG(exception))
			&& Z_TYPE(EG(user_exception_handler)) != IS_UNDEF) {
		zend_user_exception_handler();
		if (!EG(exception)) {
			return NULL;
		}
	}

	zend_object *exception = EG(exception);

	if (zend_is_unwind_exit(exception) || zend_is_graceful_exit(exception)) {
		zend_clear_exception();
		return NULL;
	}

	GC_ADDREF(exception);
	zend_clear_exception();
	return exception;
}

/* For shutdown functions, output handlers and destructors: the response is
 * over, so what they throw is only reported. */
static void fpm_worker_report_late_exception(void)
{
	zend_object *exception = fpm_worker_take_exception();

	if (exception) {
		zend_exception_error(exception, E_WARNING);
	}
}

/* Running out of memory is reported at the next safe point and unwinds like
 * exit() does, but it is a fatal error: the script must not carry on. */
static bool fpm_worker_ran_out_of_memory(void)
{
	zend_handle_delayed_oom();

	return EG(delayed_oom).state != ZEND_OOM_STATE_NONE;
}

/* The error and exception handlers. What the script installed while booting
 * stays, what a request installed does not outlive it. */
typedef struct {
	zval error_handler;
	zval exception_handler;
	int error_handler_reporting;
	zend_stack error_reporting_stack;
	zend_stack error_handlers;
	zend_stack exception_handlers;
} fpm_worker_handlers;

static fpm_worker_handlers fpm_worker_boot_handlers;
static bool fpm_worker_has_boot_handlers = false;

static void fpm_worker_copy_stack(zend_stack *to, const zend_stack *from, int size, bool zvals)
{
	char *elements = zend_stack_base(from);

	zend_stack_init(to, size);
	for (int i = 0; i < zend_stack_count(from); i++) {
		if (zvals) {
			zval copy;

			ZVAL_COPY(&copy, (zval *) (elements + i * size));
			zend_stack_push(to, &copy);
		} else {
			zend_stack_push(to, elements + i * size);
		}
	}
}

static void fpm_worker_copy_handlers(fpm_worker_handlers *to, const fpm_worker_handlers *from)
{
	ZVAL_COPY(&to->error_handler, &from->error_handler);
	ZVAL_COPY(&to->exception_handler, &from->exception_handler);
	to->error_handler_reporting = from->error_handler_reporting;
	fpm_worker_copy_stack(&to->error_reporting_stack, &from->error_reporting_stack, sizeof(int), false);
	fpm_worker_copy_stack(&to->error_handlers, &from->error_handlers, sizeof(zval), true);
	fpm_worker_copy_stack(&to->exception_handlers, &from->exception_handlers, sizeof(zval), true);
}

static void fpm_worker_destroy_handlers(fpm_worker_handlers *h)
{
	zval_ptr_dtor(&h->error_handler);
	zval_ptr_dtor(&h->exception_handler);
	zend_stack_clean(&h->error_reporting_stack, NULL, 1);
	zend_stack_clean(&h->error_handlers, (void (*)(void *)) ZVAL_PTR_DTOR, 1);
	zend_stack_clean(&h->exception_handlers, (void (*)(void *)) ZVAL_PTR_DTOR, 1);
	zend_stack_destroy(&h->error_reporting_stack);
	zend_stack_destroy(&h->error_handlers);
	zend_stack_destroy(&h->exception_handlers);
}

/* The handlers of the running request, the engine's own copy moved out */
static void fpm_worker_take_handlers(fpm_worker_handlers *h)
{
	h->error_handler = EG(user_error_handler);
	h->exception_handler = EG(user_exception_handler);
	h->error_handler_reporting = EG(user_error_handler_error_reporting);
	h->error_reporting_stack = EG(user_error_handlers_error_reporting);
	h->error_handlers = EG(user_error_handlers);
	h->exception_handlers = EG(user_exception_handlers);
}

static void fpm_worker_put_handlers(const fpm_worker_handlers *h)
{
	EG(user_error_handler) = h->error_handler;
	EG(user_exception_handler) = h->exception_handler;
	EG(user_error_handler_error_reporting) = h->error_handler_reporting;
	EG(user_error_handlers_error_reporting) = h->error_reporting_stack;
	EG(user_error_handlers) = h->error_handlers;
	EG(user_exception_handlers) = h->exception_handlers;
}

static void fpm_worker_capture_handlers(void)
{
	fpm_worker_handlers current;

	if (fpm_worker_has_boot_handlers) {
		fpm_worker_destroy_handlers(&fpm_worker_boot_handlers);
	}
	fpm_worker_take_handlers(&current);
	fpm_worker_copy_handlers(&fpm_worker_boot_handlers, &current);
	fpm_worker_has_boot_handlers = true;
}

/* Gives the engine the boot handlers, in place of the ones it has */
static void fpm_worker_install_boot_handlers(void)
{
	fpm_worker_handlers fresh;

	fpm_worker_copy_handlers(&fresh, &fpm_worker_boot_handlers);
	fpm_worker_put_handlers(&fresh);
}

static void fpm_worker_restore_handlers(void)
{
	fpm_worker_handlers current;

	if (!fpm_worker_has_boot_handlers) {
		return;
	}

	fpm_worker_take_handlers(&current);
	fpm_worker_destroy_handlers(&current);
	fpm_worker_install_boot_handlers();
	fpm_worker_destroy_handlers(&fpm_worker_boot_handlers);
	fpm_worker_has_boot_handlers = false;
}

static void fpm_worker_end_request(void)
{
	fpm_worker_count_request();

	if (fpm_worker.shutdown_functions_swapped) {
		fpm_worker_run_shutdown_functions();
		fpm_worker_report_late_exception();
	}

	zend_try {
		php_output_end_all();
		fpm_worker_report_late_exception();
	} zend_end_try();

	/* also after requests FPM answered itself: their superglobals were imported */
	php_request_reset_others_in_flight = fpm_worker.others_in_flight;
	php_request_reset(false);
	php_request_reset_others_in_flight = false;
	fpm_worker_restore_handlers();
	fpm_worker.baseline = false;
	if (fpm_worker.others_in_flight) {
		/* the requests set aside have their own state, the next one starts from here */
		php_request_reset(true);
		fpm_worker_capture_handlers();
		fpm_worker.baseline = true;
	}
	fpm_worker_report_late_exception();

	zend_try {
		fpm_worker_release_superglobals();
		fpm_worker_report_late_exception();
	} zend_end_try();

	/* a shutdown function or destructor may have run out of memory */
	if (fpm_worker_ran_out_of_memory()) {
		fpm_worker.restart = true;
		EG(delayed_oom).state = ZEND_OOM_STATE_NONE;
	}

	zend_try {
		php_output_end_all();
		if (EG(exit_status) == 255) {
			fpm_main_apply_error_header();
		}
	} zend_end_try();

	fpm_main_close_request_body();

	fpm_request_end();
	fpm_log_write(NULL);

	zend_try {
		php_output_deactivate();
	} zend_end_try();

	/* sapi_deactivate() only forgets the body: the engine would free it with
	 * the other resources, which happens when the worker script ends */
	if (SG(request_info).request_body) {
		zend_list_delete(SG(request_info).request_body->res);
		SG(request_info).request_body = NULL;
	}

	/* sends the response and closes the FastCGI request */
	zend_try {
		sapi_deactivate();
	} zend_end_try();

	if (SG(request_info).path_translated) {
		efree(SG(request_info).path_translated);
		SG(request_info).path_translated = NULL;
	}

	zend_unset_timeout();
	fpm_worker_restore_ini();
	zend_set_memory_limit(PG(memory_limit));

	if (PG(last_error_message)) {
		zend_string_release(PG(last_error_message));
		PG(last_error_message) = NULL;
	}
	if (PG(last_error_file)) {
		zend_string_release(PG(last_error_file));
		PG(last_error_file) = NULL;
	}
	PG(last_error_type) = 0;
	PG(last_error_lineno) = 0;

	fpm_stdio_flush_child();

	fpm_worker.in_request = false;
}

/* Opcache can only restart once no process uses its memory, which a worker
 * script does for as long as it runs. A script started while the restart was
 * already pending serves a request before it makes way again. */
static bool fpm_worker_opcache_wants_restart(void)
{
	bool served = fpm_worker.requests > fpm_worker.requests_at_boot;

	if (zend_accel_restart_is_pending()) {
		return !fpm_worker.pending_at_boot || served;
	}

	/* booted during a restart: this script never got to use the cache */
	return served && zend_accel_request_is_uncached();
}

static bool fpm_worker_idle(void)
{
	if (fpm_worker_opcache_wants_restart()) {
		fpm_worker.restart = fpm_worker.opcache_restart = true;
		return false;
	}

	return true;
}

/* Warnings about the request, e.g. a body over post_max_size, must not reach
 * the error handler the application installed while booting. */
static bool fpm_worker_read_request(void)
{
	zval error_handler;
	bool handled = true;

	ZVAL_COPY_VALUE(&error_handler, &EG(user_error_handler));
	ZVAL_UNDEF(&EG(user_error_handler));

	zend_try {
		fpm_worker_bind();
		if (SG(request_info).request_method) {
			fpm_worker_import_superglobals();
			handled = false;
		}
	} zend_end_try();

	ZVAL_COPY_VALUE(&EG(user_error_handler), &error_handler);

	return !handled;
}

/* Waits for a request the worker script has to handle. Requests FPM answers
 * itself, such as ping and status, are served on the way. */
static bool fpm_worker_accept(bool (*idle)(void))
{
	bool accepted = false;

	fcgi_request_set_idle_hook(fpm_worker.request, idle);

	while (!fpm_worker.stop && !fpm_worker.restart) {
		if (fcgi_accept_request(fpm_worker.request) < 0) {
			if (!fpm_worker.restart) {
				fpm_worker.stop = true;
			}
			break;
		}

		fpm_worker_leave_unbound();
		fpm_worker.in_request = true;
		fpm_worker.counted = false;
		zend_memory_reset_peak_usage();

		if (fpm_worker_read_request() && !fpm_status_handle_request()) {
			accepted = true;
			break;
		}

		fpm_worker_end_request();
		fpm_worker_unbind();
	}

	fcgi_request_set_idle_hook(fpm_worker.request, NULL);

	return accepted;
}

/*
 * Experimental: several requests per child.
 *
 * With "worker.concurrency" above 1 each request runs on its own C and VM
 * stack. When PHP is about to wait for a socket or sleeps, the request's global
 * state is set aside and another request runs. Only one runs at a time.
 *
 * Objects, statics and globals of the application are shared by the requests in
 * flight. A request that started a session does not yield anymore.
 */

static const char *const fpm_async_superglobals[] = {"_GET", "_POST", "_COOKIE", "_SERVER", "_FILES", "_REQUEST"};

#define FPM_ASYNC_SUPERGLOBALS (sizeof(fpm_async_superglobals) / sizeof(fpm_async_superglobals[0]))

typedef struct {
	fcgi_request *request;
	bool active;
	bool done;
	bool bailed;
	bool aborting;
	/* when a connection was accepted whose request was not read yet */
	uint64_t pending_since;
	/* when the request started, and how long it has run: max_execution_time
	 * counts what it ran, not what it waited */
	uint64_t started;
	uint64_t executed;

	zend_fiber_context context;
	/* where to continue it, and where it goes back to */
	zend_fiber_context *resume_context;
	zend_fiber_context *caller;
	zend_fcall_info_cache fcc;

	/* what it is waiting for */
	struct pollfd *fds;
	unsigned int nfds;
	uint64_t deadline;
	int wait_result;

	/* request state while suspended */
	sapi_globals_struct sapi;
	zend_output_globals output;
	zval superglobals[FPM_ASYNC_SUPERGLOBALS];
	char *module_state;
	fpm_worker_handlers handlers;
	HashTable ini_current;
	bool has_ini_current;
	zval http_globals[NUM_TRACK_VARS];
	HashTable *shutdown_functions;
	HashTable ini_before;
	bool has_ini_before;
	int connection_status;
	int header_is_being_sent;
	int exit_status;
	bool counted;
} fpm_async_slot;

static struct {
	fpm_async_slot *slots;
	int size;
	int active;
	fpm_async_slot *current;
} fpm_async;

static zend_function fpm_async_frame = {ZEND_INTERNAL_FUNCTION};

static uint64_t fpm_async_now(void)
{
	struct timespec now;

	clock_gettime(CLOCK_MONOTONIC, &now);
	return (uint64_t) now.tv_sec * 1000 + now.tv_nsec / 1000000;
}

/* A started session holds a lock another request would wait on, so a request with
 * one open does not give way. */
static bool fpm_async_session_active(void)
{
#ifdef HAVE_PHP_SESSION
	return php_get_session_status() == php_session_active;
#else
	return false;
#endif
}

/* php_io_wait_handler: suspends the running request instead of blocking */
static int fpm_async_wait(struct pollfd *fds, unsigned int nfds, int timeout_ms)
{
	fpm_async_slot *slot = fpm_async.current;
	zend_fiber_transfer transfer = {0};

	if (!slot || slot->aborting || zend_fiber_switch_blocked()
			|| fpm_async_session_active()) {
		return poll(fds, nfds, timeout_ms);
	}

	for (unsigned int i = 0; i < nfds; i++) {
		fds[i].revents = 0;
	}

	slot->fds = fds;
	slot->nfds = nfds;
	slot->deadline = timeout_ms < 0 ? 0 : fpm_async_now() + timeout_ms;
	slot->resume_context = EG(current_fiber_context);

	transfer.context = slot->caller;
	ZVAL_NULL(&transfer.value);
	zend_fiber_switch_context(&transfer);

	if (slot->aborting) {
		zend_bailout();
	}

	return slot->wait_result;
}

static ZEND_STACK_ALIGNED void fpm_async_execute(zend_fiber_transfer *transfer)
{
	fpm_async_slot *slot = fpm_async.current;
	zend_execute_data frame;

	EG(vm_stack) = NULL;

	zend_first_try {
		zend_vm_stack stack = zend_vm_stack_new_page(16 * 1024, NULL);
		zval retval;

		EG(vm_stack) = stack;
		EG(vm_stack_top) = stack->top;
		EG(vm_stack_end) = stack->end;
		EG(vm_stack_page_size) = 16 * 1024;

		memset(&frame, 0, sizeof(frame));
		frame.func = &fpm_async_frame;
		EG(current_execute_data) = &frame;
		EG(active_fiber) = NULL;
		EG(jit_trace_num) = 0;
#ifdef ZEND_CHECK_STACK_LIMIT
		EG(stack_base) = zend_fiber_stack_base(slot->context.stack);
		EG(stack_limit) = zend_fiber_stack_limit(slot->context.stack);
#endif

		ZVAL_UNDEF(&retval);
		zend_call_known_fcc(&slot->fcc, &retval, 0, NULL, NULL);
		zval_ptr_dtor(&retval);

		if (fpm_worker_ran_out_of_memory()) {
			zend_bailout();
		}

		zend_object *exception = fpm_worker_take_exception();
		if (exception) {
			zend_exception_error(exception, E_ERROR);
			zend_bailout();
		}
	} zend_catch {
		slot->bailed = true;
	} zend_end_try();

	if (EG(vm_stack)) {
		zend_vm_stack_destroy();
	}

	slot->done = true;
	transfer->context = slot->caller;
	ZVAL_NULL(&transfer->value);
	transfer->flags = 0;
}

/* The directives the request changed, with the values it gave them. They are put
 * back to what the script configured, which is what other requests start from. */
static void fpm_async_park_ini(fpm_async_slot *slot)
{
	zend_string *name;
	zend_ini_entry *entry;

	zend_hash_init(&slot->ini_current, 0, NULL, fpm_worker_ini_value_dtor, 0);
	slot->has_ini_current = true;

	if (EG(modified_ini_directives)) {
		ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(EG(modified_ini_directives), name, entry) {
			zval *before = fpm_worker.has_ini_before ? zend_hash_find(&fpm_worker.ini_before, name) : NULL;
			zval value;

			if (!entry->value || (before && fpm_worker_ini_is_unchanged(before, entry))) {
				continue;
			}
			ZVAL_STR_COPY(&value, entry->value);
			zend_hash_add_new(&slot->ini_current, name, &value);
		} ZEND_HASH_FOREACH_END();
	}

	fpm_worker_restore_ini_values();
}

static void fpm_async_unpark_ini(fpm_async_slot *slot)
{
	zend_string *name;
	zval *value;

	if (!slot->has_ini_current) {
		return;
	}

	ZEND_HASH_MAP_FOREACH_STR_KEY_VAL(&slot->ini_current, name, value) {
		zend_try {
			zend_alter_ini_entry_ex(name, Z_STR_P(value), PHP_INI_SYSTEM, PHP_INI_STAGE_RUNTIME, /* force_change */ true);
		} zend_end_try();
	} ZEND_HASH_FOREACH_END();

	zend_hash_destroy(&slot->ini_current);
	slot->has_ini_current = false;
}

/* Moves the state of the running request into its slot */
static void fpm_async_park(fpm_async_slot *slot)
{
	slot->sapi = sapi_globals;
	slot->output = output_globals;
	php_request_state_save(slot->module_state);

	for (size_t i = 0; i < FPM_ASYNC_SUPERGLOBALS; i++) {
		zval *value = zend_hash_str_find(&EG(symbol_table), fpm_async_superglobals[i], strlen(fpm_async_superglobals[i]));

		ZVAL_UNDEF(&slot->superglobals[i]);
		if (value) {
			ZVAL_COPY(&slot->superglobals[i], value);
			zend_hash_str_del(&EG(symbol_table), fpm_async_superglobals[i], strlen(fpm_async_superglobals[i]));
		}
	}
	for (int i = 0; i < NUM_TRACK_VARS; i++) {
		/* $_ENV is shared */
		if (i != TRACK_VARS_ENV) {
			ZVAL_COPY_VALUE(&slot->http_globals[i], &PG(http_globals)[i]);
			ZVAL_UNDEF(&PG(http_globals)[i]);
		}
	}

	fpm_worker_take_handlers(&slot->handlers);
	fpm_worker_install_boot_handlers();
	fpm_async_park_ini(slot);

	slot->shutdown_functions = BG(user_shutdown_function_names);
	BG(user_shutdown_function_names) = fpm_worker.boot_shutdown_functions;
	fpm_worker.shutdown_functions_swapped = false;

	slot->ini_before = fpm_worker.ini_before;
	slot->has_ini_before = fpm_worker.has_ini_before;
	fpm_worker.has_ini_before = false;

	slot->connection_status = PG(connection_status);
	slot->header_is_being_sent = PG(header_is_being_sent);
	slot->exit_status = EG(exit_status);
	slot->counted = fpm_worker.counted;
	fpm_worker.in_request = false;

	fpm_worker_unbind();
}

static void fpm_async_unpark(fpm_async_slot *slot)
{
	fpm_worker_leave_unbound();

	sapi_globals = slot->sapi;
	output_globals = slot->output;
	php_request_state_restore(slot->module_state);

	for (size_t i = 0; i < FPM_ASYNC_SUPERGLOBALS; i++) {
		if (!Z_ISUNDEF(slot->superglobals[i])) {
			zend_hash_str_update(&EG(symbol_table), fpm_async_superglobals[i],
				strlen(fpm_async_superglobals[i]), &slot->superglobals[i]);
		}
	}
	for (int i = 0; i < NUM_TRACK_VARS; i++) {
		if (i != TRACK_VARS_ENV) {
			zval_ptr_dtor_nogc(&PG(http_globals)[i]);
			ZVAL_COPY_VALUE(&PG(http_globals)[i], &slot->http_globals[i]);
		}
	}

	{
		fpm_worker_handlers boot;

		fpm_worker_take_handlers(&boot);
		fpm_worker_destroy_handlers(&boot);
		fpm_worker_put_handlers(&slot->handlers);
	}
	fpm_async_unpark_ini(slot);

	fpm_worker.boot_shutdown_functions = BG(user_shutdown_function_names);
	BG(user_shutdown_function_names) = slot->shutdown_functions;
	fpm_worker.shutdown_functions_swapped = true;

	fpm_worker.ini_before = slot->ini_before;
	fpm_worker.has_ini_before = slot->has_ini_before;

	PG(connection_status) = slot->connection_status;
	PG(header_is_being_sent) = slot->header_is_being_sent;
	EG(exit_status) = slot->exit_status;
	fpm_worker.counted = slot->counted;
	fpm_worker.request = slot->request;
	fpm_worker.in_request = true;
}

/* Runs the request until it waits again or is done */
static void fpm_async_switch_to(fpm_async_slot *slot)
{
	zend_fiber_transfer transfer = {0};

	slot->caller = EG(current_fiber_context);
	fpm_async.current = slot;

	if (PG(max_input_time) != -1) {
		zend_long limit = zend_ini_long_literal("max_execution_time");

		if (limit > 0) {
			zend_long left = limit * 1000 - (zend_long) slot->executed;

			/* one more second at least, the timer has that resolution */
			zend_set_timeout(left > 0 ? (left + 999) / 1000 : 1, 0);
		}
	}

	uint64_t slice = fpm_async_now();

	transfer.context = slot->resume_context;
	ZVAL_NULL(&transfer.value);
	zend_fiber_switch_context(&transfer);

	slot->executed += fpm_async_now() - slice;
	zend_unset_timeout();
	fpm_async.current = NULL;
}

static void fpm_async_finish(fpm_async_slot *slot)
{
	slot->active = false;
	fpm_async.active--;
	zend_fcc_dtor(&slot->fcc);

	fpm_worker.others_in_flight = fpm_async.active > 0;
	fpm_worker_end_request();
	fpm_worker.others_in_flight = false;
	fpm_worker_unbind();
}

/* Switches to a request and deals with how it came back. Returns true once it
 * is over. */
static bool fpm_async_run(fpm_async_slot *slot)
{
	fpm_async_switch_to(slot);

	if (!slot->done) {
		fpm_async_park(slot);
		return false;
	}

	return true;
}

/* request_terminate_timeout, for one request: the others keep going */
static void fpm_async_expire(fpm_async_slot *slot, int seconds)
{
	zlog(ZLOG_WARNING, "child %d, request timed out (%d sec), terminating it", (int) getpid(), seconds);

	slot->aborting = true;
	fpm_async_unpark(slot);
	fpm_async_switch_to(slot);
	if (!SG(headers_sent)) {
		SG(sapi_headers).http_response_code = 500;
	}
	fpm_async_finish(slot);
	/* it was stopped half way through whatever it did */
	fpm_worker.restart = true;
}

/* Unwinds every suspended request, each one still gets a response */
static void fpm_async_abort(void)
{
	for (int i = 0; i < fpm_async.size; i++) {
		fpm_async_slot *slot = &fpm_async.slots[i];

		if (!slot->active) {
			continue;
		}

		slot->aborting = true;
		fpm_async_unpark(slot);
		fpm_async_switch_to(slot);
		if (!SG(headers_sent)) {
			SG(sapi_headers).http_response_code = 500;
		}
		fpm_async_finish(slot);
	}
	php_io_wait_handler = NULL;
}

static void fpm_async_start(fpm_async_slot *slot, zend_fcall_info_cache *fcc)
{
	fpm_worker.request = slot->request;
	fpm_worker_leave_unbound();
	fpm_worker.in_request = true;
	fpm_worker.counted = false;

	if (!fpm_worker_read_request() || fpm_status_handle_request()) {
		fpm_worker.others_in_flight = fpm_async.active > 0;
		fpm_worker_end_request();
		fpm_worker.others_in_flight = false;
		fpm_worker_unbind();
		return;
	}

	if (!fpm_worker.baseline) {
		php_request_reset(true);
		fpm_worker_capture_handlers();
		fpm_worker.baseline = true;
	}

	PG(ignore_user_abort) = 1;
	fpm_worker_swap_shutdown_functions();
	EG(exit_status) = 0;

	if (zend_fiber_init_context(&slot->context, fpm_async_execute, fpm_async_execute, EG(fiber_stack_size)) == FAILURE) {
		/* no stack for another request: this one is told so, the rest go on */
		zend_unset_timeout();
		SG(sapi_headers).http_response_code = 503;
		fpm_worker.others_in_flight = fpm_async.active > 0;
		fpm_worker_end_request();
		fpm_worker.others_in_flight = false;
		fpm_worker_unbind();
		return;
	}

	slot->active = true;
	slot->started = fpm_async_now();
	slot->executed = 0;
	slot->done = slot->bailed = slot->aborting = false;
	fpm_async.active++;
	zend_fcc_dup(&slot->fcc, fcc);
	slot->resume_context = &slot->context;
}

static bool fpm_async_never_wait(void)
{
	return false;
}

static void fpm_async_init(void)
{
	if (fpm_async.slots) {
		return;
	}

	fpm_async.size = fpm_php_worker_concurrency();
	fpm_async.slots = calloc(fpm_async.size, sizeof(*fpm_async.slots));

	for (int i = 0; i < fpm_async.size; i++) {
		fpm_async.slots[i].request = fcgi_init_request(
			fcgi_request_get_listen_fd(fpm_worker.request), NULL, NULL, NULL);
		fcgi_request_set_idle_hook(fpm_async.slots[i].request, fpm_async_never_wait);
		fpm_async.slots[i].module_state = malloc(php_request_state_size() + 1);
	}

	/* a child that lost the race for a connection must not block in accept() */
	int listen_fd = fcgi_request_get_listen_fd(fpm_worker.request);
	fcntl(listen_fd, F_SETFL, fcntl(listen_fd, F_GETFL) | O_NONBLOCK);
}

/* The event loop. Returns true when a request was completed, false when the
 * script should end and nothing is in flight. */
static bool fpm_async_handle_request(zend_fcall_info *fci, zend_fcall_info_cache *fcc)
{
	struct pollfd *fds = NULL;
	size_t fds_size = 0;
	bool completed = false;

	static int failed_accepts = 0;

	fpm_async_init();
	fcgi_set_concurrent(1);
	php_io_wait_handler = fpm_async_wait;

	while (!completed) {
		bool draining = fpm_worker.stop || fpm_worker.restart || fcgi_in_shutdown()
			|| fpm_worker_opcache_wants_restart();
		size_t nfds = 0, needed = fpm_async.size + 1;
		uint64_t now = fpm_async_now();
		int timeout = 500;

		/* connections accepted but not read yet are still owed an answer */
		int pending = 0;
		for (int i = 0; i < fpm_async.size; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];

			pending += !slot->active && slot->pending_since && fcgi_request_get_fd(slot->request) >= 0;
		}

		if (draining && !fpm_async.active && !pending) {
			if (fcgi_in_shutdown()) {
				fpm_worker.stop = true;
			} else if (!fpm_worker.stop) {
				fpm_worker.restart = fpm_worker.opcache_restart = true;
			}
			break;
		}

		for (int i = 0; i < fpm_async.size; i++) {
			needed += fpm_async.slots[i].active ? fpm_async.slots[i].nfds : 0;
		}
		if (needed > fds_size) {
			fds_size = needed * 2;
			fds = safe_erealloc(fds, fds_size, sizeof(*fds), 0);
		}

		/* what the suspended requests wait for */
		for (int i = 0; i < fpm_async.size; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];

			if (!slot->active) {
				continue;
			}
			if (slot->resume_context == &slot->context && slot->context.status == ZEND_FIBER_STATUS_INIT) {
				timeout = 0;
				continue;
			}
			if (slot->nfds) {
				memcpy(&fds[nfds], slot->fds, slot->nfds * sizeof(*fds));
				nfds += slot->nfds;
			}
			if (slot->deadline) {
				int left = slot->deadline > now ? (int) (slot->deadline - now) : 0;
				timeout = MIN(timeout, left);
			}
		}

		/* and what new requests arrive on */
		size_t first_incoming = nfds;
		bool listening = false;
		for (int i = 0; i < fpm_async.size; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];
			int fd;

			if (slot->active) {
				continue;
			}
			fd = fcgi_request_get_fd(slot->request);
			if (draining && !(fd >= 0 && slot->pending_since)) {
				continue;
			}
			if (fd < 0) {
				if (listening) {
					continue;
				}
				listening = true;
				fd = fcgi_request_get_listen_fd(slot->request);
			}
			fds[nfds++] = (struct pollfd) {.fd = fd, .events = POLLIN};
		}
		if (!draining && !listening) {
			/* every free slot keeps an idle connection: a new one takes the place of one of them */
			fds[nfds++] = (struct pollfd) {.fd = fcgi_request_get_listen_fd(fpm_async.slots[0].request), .events = POLLIN};
		}

		if (poll(fds, nfds, timeout) < 0 && errno != EINTR) {
			fpm_worker.stop = true;
			continue;
		}
		now = fpm_async_now();

		/* a connection that stays silent does not hold a slot forever */
		for (int i = 0; i < fpm_async.size; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];

			if (!slot->active && slot->pending_since && now - slot->pending_since > 5000) {
				fcgi_close(slot->request, 1, 0);
				slot->pending_since = 0;
			}
		}

		/* requests that ran past request_terminate_timeout */
		int terminate = fpm_php_worker_terminate_timeout();
		for (int i = 0; terminate > 0 && i < fpm_async.size; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];

			if (slot->active && !slot->aborting && slot->context.status == ZEND_FIBER_STATUS_SUSPENDED
					&& now - slot->started >= (uint64_t) terminate * 1000) {
				/* the poll set no longer matches the slots */
				fpm_async_expire(slot, terminate);
				goto next_iteration;
			}
		}

		/* continue the requests that can run */
		size_t at = 0;
		for (int i = 0; i < fpm_async.size && !completed; i++) {
			fpm_async_slot *slot = &fpm_async.slots[i];
			int ready = 0;

			if (!slot->active) {
				continue;
			}
			if (slot->context.status == ZEND_FIBER_STATUS_INIT) {
				continue;
			}
			for (unsigned int n = 0; n < slot->nfds; n++) {
				slot->fds[n].revents = fds[at + n].revents;
				ready += fds[at + n].revents != 0;
			}
			at += slot->nfds;

			if (!ready && (!slot->deadline || slot->deadline > now)) {
				continue;
			}

			slot->wait_result = ready;
			fpm_async_unpark(slot);
			if (fpm_async_run(slot)) {
				bool bailed = slot->bailed;

				fpm_async_finish(slot);
				completed = true;
				if (bailed) {
					/* The application may be left half way through something: do not
					 * reuse it, but let the requests that are running finish. */
					fpm_worker.restart = true;
				}
			}
		}

		if (completed) {
			break;
		}

		/* take one new request */
		for (size_t n = first_incoming; n < nfds; n++) {
			fpm_async_slot *slot = NULL;

			if (!fds[n].revents) {
				continue;
			}
			for (int i = 0; i < fpm_async.size && !slot; i++) {
				fpm_async_slot *candidate = &fpm_async.slots[i];
				int fd = fcgi_request_get_fd(candidate->request);

				if (!candidate->active && (fd == fds[n].fd
						|| (fd < 0 && fds[n].fd == fcgi_request_get_listen_fd(candidate->request)))) {
					slot = candidate;
				}
			}
			if (!slot && fds[n].fd == fcgi_request_get_listen_fd(fpm_async.slots[0].request)) {
				for (int i = 0; i < fpm_async.size && !slot; i++) {
					fpm_async_slot *idle = &fpm_async.slots[i];

					if (!idle->active && !idle->pending_since && fcgi_request_get_fd(idle->request) >= 0) {
						fcgi_close(idle->request, 1, 0);
						slot = idle;
					}
				}
			}
			if (!slot) {
				continue;
			}
			int accepted = fcgi_accept_request(slot->request);
			if (accepted == -2) {
				/* connected, nothing read yet: it comes back when the socket is readable */
				slot->pending_since = fpm_async_now();
				continue;
			}
			slot->pending_since = 0;
			if (accepted < 0) {
				/* e.g. out of descriptors: the socket stays readable, do not spin on it */
				if (!fcgi_in_shutdown() && ++failed_accepts >= 100) {
					zlog(ZLOG_ERROR, "child %d, accepting connections keeps failing, stopping", (int) getpid());
					fpm_worker.stop = true;
				}
				continue;
			}
			failed_accepts = 0;

			int before = fpm_async.active;
			fpm_async_start(slot, fcc);
			if (fpm_async.active == before) {
				continue;
			}
			if (fpm_async_run(slot)) {
				bool bailed = slot->bailed;

				fpm_async_finish(slot);
				completed = true;
				if (bailed) {
					/* The application may be left half way through something: do not
					 * reuse it, but let the requests that are running finish. */
					fpm_worker.restart = true;
				}
			}
			break;
		}
	next_iteration:;
	}

	if (fds) {
		efree(fds);
	}

	if (!completed) {
		php_io_wait_handler = NULL;
	}

	return completed;
}

/* {{{ Waits for the next request and passes control to the handler */
PHP_FUNCTION(fpm_handle_request)
{
	zend_fcall_info fci;
	zend_fcall_info_cache fcc;
	zval retval;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_FUNC(fci, fcc)
	ZEND_PARSE_PARAMETERS_END();

	if (!fpm_worker.request) {
		zend_throw_error(NULL, "fpm_handle_request() can only be called by a worker script, see the \"worker.script\" pool directive");
		RETURN_THROWS();
	}

	if (fpm_worker.in_request) {
		zend_throw_error(NULL, "fpm_handle_request() cannot be called while a request is being handled");
		RETURN_THROWS();
	}

	if (!fpm_worker.ready) {
		fpm_worker.ready = true;
		fpm_worker_release_superglobals();
	}

	if (fpm_worker_opcache_wants_restart()) {
		fpm_worker.restart = fpm_worker.opcache_restart = true;
	}

	zend_unset_timeout();

	if (fpm_php_worker_concurrency() > 1) {
		RETURN_BOOL(fpm_async_handle_request(&fci, &fcc));
	}

	if (!fpm_worker_accept(fpm_worker_idle)) {
		RETURN_FALSE;
	}

	php_request_reset(true);
	fpm_worker_capture_handlers();

	/* A client going away must not unwind the worker script. */
	PG(ignore_user_abort) = 1;

	if (PG(max_input_time) != -1) {
		zend_set_timeout(zend_ini_long_literal("max_execution_time"), 0);
	}

	fpm_request_executing();
	fpm_worker_swap_shutdown_functions();
	EG(exit_status) = 0;

	ZVAL_UNDEF(&retval);
	fci.retval = &retval;
	zend_call_function(&fci, &fcc);
	zval_ptr_dtor(&retval);

	if (fpm_worker_ran_out_of_memory()) {
		zend_bailout();
	}

	zend_object *exception = fpm_worker_take_exception();

	if (exception) {
		/* An exception nothing handled may have left the application half way
		 * through something. Report it, then let fpm_worker_run() finish the
		 * request and restart the script. */
		zend_exception_error(exception, E_ERROR);
		zend_bailout();
	}

	fpm_worker_end_request();
	fpm_worker_unbind();

	RETURN_TRUE;
}
/* }}} */

static bool fpm_worker_start_script_request(void)
{
	SG(server_context) = (void *) fpm_worker.request;
	SG(request_info).request_method = NULL;
	SG(request_info).path_translated = NULL;
	SG(request_info).query_string = NULL;
	SG(request_info).request_uri = NULL;
	SG(request_info).content_type = NULL;
	SG(request_info).content_length = 0;
	fpm_worker_unbound = true;

	if (php_request_startup() == FAILURE) {
		return false;
	}

	fpm_worker.pending_at_boot = zend_accel_restart_is_pending();
	fpm_worker.requests_at_boot = fpm_worker.requests;

	/* $_ENV outlives requests, so fill it now, while there are no request
	 * parameters it could capture */
	zend_is_auto_global(ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_ENV));

	SG(request_info).no_headers = 1;
	/* this is not a response, sapi_deactivate() must not close anything */
	SG(sapi_started) = 0;

	return true;
}

static void fpm_async_abort(void);

/* Ends the request the engine knows about: the whole run of the worker script. */
static void fpm_worker_end_script_request(void)
{
	/* requests still suspended when the script ended */
	fpm_async_abort();

	/* a request the script did not get to finish, e.g. after a fatal error */
	bool interrupted = fpm_worker.in_request;

	if (interrupted) {
		fpm_worker_count_request();
		fpm_worker_merge_shutdown_functions();
		fpm_main_close_request_body();
		if (EG(exit_status) == 255) {
			fpm_main_apply_error_header();
		}
		fpm_request_end();
		fpm_log_write(NULL);
		if (SG(request_info).path_translated) {
			efree(SG(request_info).path_translated);
			SG(request_info).path_translated = NULL;
		}
	}

	/* the engine shutdown restores every directive and resets every module */
	fpm_worker_forget_ini();
	php_request_shutdown((void *) 0);

	if (interrupted) {
		fpm_stdio_flush_child();
		fpm_worker.in_request = false;
	}
	fpm_worker_unbound = false;
}

/* The script never asked for a request: answer one with an error instead of
 * restarting the script in a busy loop. */
static void fpm_worker_fail_request(const char *script)
{
	if (!fpm_worker_start_script_request()) {
		fpm_worker.stop = true;
		return;
	}

	if (fpm_worker_accept(NULL)) {
		zlog(ZLOG_ERROR, "worker script '%s' did not call fpm_handle_request()", script);
		SG(sapi_headers).http_response_code = 500;
		fpm_worker_end_request();
		fpm_worker_unbind();
	}

	fpm_worker_end_script_request();
}

void fpm_worker_run(fcgi_request *request, const char *script, int max_requests)
{
	fpm_worker.request = request;
	fpm_worker.max_requests = max_requests;

	while (!fpm_worker.stop) {
		zend_file_handle file_handle;

		/* a script that fails before calling fpm_handle_request() answers on the plain path */
		fcgi_set_concurrent(0);

		if (fpm_worker.opcache_restart) {
			/* Booting right away would only block the restart again. Wait until
			 * it happened or there is something to do. */
			while (zend_accel_restart_is_pending() && !fcgi_in_shutdown()
					&& !fcgi_request_wait(request, 500)) {
			}
			fpm_worker.opcache_restart = false;
			if (fcgi_in_shutdown()) {
				break;
			}
		}

		fpm_worker.ready = false;
		fpm_worker.restart = false;

		if (!fpm_worker_start_script_request()) {
			break;
		}

		zend_stream_init_filename(&file_handle, script);
		EG(exit_status) = 0;
		php_execute_script(&file_handle);
		zend_destroy_file_handle(&file_handle);

		bool ready = fpm_worker.ready;

		fpm_worker_end_script_request();

		if (!ready && !fpm_worker.stop) {
			fpm_worker_fail_request(script);
		}
	}

	if (fpm_worker.max_requests && fpm_worker.requests >= fpm_worker.max_requests) {
		fcgi_finish_request(request, 0);
	}

	fpm_worker.request = NULL;
}
