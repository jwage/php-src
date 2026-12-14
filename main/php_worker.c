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

#include "php.h"
#include "php_globals.h"
#include "php_output.h"
#include "SAPI.h"
#include "zend_exceptions.h"
#include "zend_globals_macros.h"
#include "php_request_context.h"
#include "php_worker.h"

PHPAPI void php_worker_import_superglobals(void)
{
	zend_auto_global *auto_global;

	zval_ptr_dtor_nogc(&PG(http_globals)[TRACK_VARS_FILES]);
	ZVAL_UNDEF(&PG(http_globals)[TRACK_VARS_FILES]);

	ZEND_HASH_MAP_FOREACH_PTR(CG(auto_globals), auto_global) {
		if (zend_string_equals(auto_global->name, ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_ENV))
				|| !auto_global->auto_global_callback) {
			continue;
		}

		/* $_REQUEST is only built on demand, unless a script of this thread has used
		 * it: it is in the symbol table while one is, or it was built before another
		 * request was set aside (which takes it out). A handler compiled while the
		 * script booted is not compiled again, so nothing else would build it. */
		if (auto_global->jit
				&& !zend_string_equals(auto_global->name, ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_SERVER))) {
			if (zend_hash_exists(&EG(symbol_table), auto_global->name)) {
				php_request_jit_global_built(auto_global->name);
			} else if (!php_request_jit_global_was_built(auto_global->name)) {
				auto_global->armed = 1;
				continue;
			}
		}

		auto_global->armed = auto_global->auto_global_callback(auto_global->name);
	} ZEND_HASH_FOREACH_END();
}

/* How often php_worker_release_superglobals() goes over the request data. */
#define PHP_WORKER_RELEASE_PASSES 8

/* One pass over the request data. Returns whether anything was released. */
static bool php_worker_release_superglobals_once(void)
{
	bool released = false;

	for (size_t i = 0; i < PHP_REQUEST_SUPERGLOBAL_COUNT; i++) {
		const char *name = php_request_superglobal_names[i];
		zval *value = zend_hash_str_find(&EG(symbol_table), name, strlen(name));

		if (!value) {
			continue;
		}

		if (!strcmp(name, "_SESSION")) {
			zend_hash_str_del(&EG(symbol_table), name, strlen(name));
			released = true;
			continue;
		}

		ZVAL_DEREF(value);

		if (Z_TYPE_P(value) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL_P(value)) == 0) {
			continue;
		}

		zval garbage;
		ZVAL_COPY_VALUE(&garbage, value);
		ZVAL_EMPTY_ARRAY(value);
		zval_ptr_dtor(&garbage);
		released = true;
	}

	return released;
}

PHPAPI bool php_worker_release_superglobals(void)
{
	/* a destructor that runs while the arrays are emptied may put something into
	 * one of them: go on until a pass finds nothing (bounded, so that a destructor
	 * that always stores something cannot hold the thread) */
	bool released = false;

	for (int pass = 0; pass < PHP_WORKER_RELEASE_PASSES && php_worker_release_superglobals_once(); pass++) {
		released = true;
	}

	return released;
}

PHPAPI zend_object *php_worker_take_exception(void)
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

PHPAPI void php_worker_report_late_exception(void)
{
	zend_object *exception = php_worker_take_exception();

	if (exception) {
		zend_exception_error(exception, E_WARNING);
	}
}

PHPAPI bool php_worker_ran_out_of_memory(void)
{
	zend_handle_delayed_oom();

	return EG(delayed_oom).state != ZEND_OOM_STATE_NONE;
}

PHPAPI void php_worker_clear_out_of_memory(void)
{
	EG(delayed_oom).state = ZEND_OOM_STATE_NONE;
}

PHPAPI void php_worker_boot_done(void)
{
	php_request_state_mark_baseline(false);
}

PHPAPI void php_worker_request_begin(void)
{
	/* a request that starts has not set anything aside yet */
	php_request_shutdown_functions_forget();
	php_request_ini_track();
	php_request_shutdown_functions_isolate();
}

PHPAPI zend_result php_worker_request_complete(void)
{
	zend_result result = SUCCESS;
	bool was_unclean = CG(unclean_shutdown);

	zend_try {
		if (php_request_shutdown_functions_isolated()) {
			php_request_shutdown_functions_run();
			php_worker_report_late_exception();
		}
	} zend_catch {
		result = FAILURE;
	} zend_end_try();

	zend_try {
		php_output_end_all();
		php_worker_report_late_exception();
	} zend_catch {
		result = FAILURE;
		/* a handler that bailed out is still marked as running, and the others would
		 * run into that: nothing more is asked of them */
		php_output_abandon_all();
	} zend_end_try();

	/* php_call_shutdown_functions() catches a fatal error of a function itself,
	 * and only leaves this behind */
	if (!was_unclean && CG(unclean_shutdown)) {
		result = FAILURE;
	}

	return result;
}

PHPAPI zend_result php_worker_request_end(bool others_running)
{
	zend_result result = php_worker_request_complete();

	if (php_request_state_reset(others_running) == FAILURE) {
		result = FAILURE;
	}
	if (others_running && result == SUCCESS) {
		/* the requests set aside have their own state, the next one starts from here */
		php_request_state_mark_baseline(true);
	}

	zend_try {
		php_worker_report_late_exception();
		php_worker_release_superglobals();
		php_worker_report_late_exception();
	} zend_catch {
		result = FAILURE;
	} zend_end_try();

	return result;
}

static void php_worker_clear_last_error(void)
{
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
}

PHPAPI zend_result php_worker_request_cleanup(void)
{
	zend_result result = php_request_ini_restore();

	zend_set_memory_limit(PG(memory_limit));
	php_worker_clear_last_error();

	return result;
}

PHPAPI void php_worker_request_abort(void)
{
	php_request_shutdown_functions_merge();
	php_request_ini_forget();
}

PHPAPI void php_worker_counter_begin(php_worker_counter *counter)
{
	counter->counted = false;
}

PHPAPI bool php_worker_counter_count(php_worker_counter *counter)
{
	if (counter->counted) {
		return false;
	}
	counter->counted = true;
	counter->requests++;

	return php_worker_counter_exhausted(counter);
}

PHPAPI bool php_worker_counter_exhausted(const php_worker_counter *counter)
{
	return counter->max_requests && counter->requests >= counter->max_requests;
}
