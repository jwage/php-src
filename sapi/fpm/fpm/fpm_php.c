	/* (c) 2007,2008 Andrei Nigmatulin */

#include "fpm_config.h"

#include <stdlib.h>
#include <string.h>
#include <stdio.h>

#include "php.h"
#include "php_main.h"
#include "php_ini.h"
#include "ext/standard/dl.h"

#include "fastcgi.h"

#include "fpm.h"
#include "fpm_php.h"
#include "php_offload.h"
#include "fpm_cleanup.h"
#include "fpm_worker_pool.h"
#include "zlog.h"

static char **limit_extensions = NULL;
static char *worker_script = NULL;
static int worker_concurrency = 1;
static int worker_threads = 1;
static int worker_terminate_timeout = 0;
static int worker_blocking_warning = 0;

#ifdef ZTS
/*
 * With worker.threads the pool's php_value, php_admin_value, php_flag, php_admin_flag
 * and disable_functions have to reach every PHP thread: a thread builds its ini
 * directives and its function table from the process wide defaults (php.ini), not
 * from the thread that applied the pool's settings, which serves no request. So the
 * settings are kept, in the order they are applied, and each thread applies them to
 * its own tables when it starts (fpm_php_apply_thread_ini()). The pool configuration
 * is freed in the child, hence the copies.
 *
 * The threads FPM starts apply them before their script runs. A thread that FPM did
 * not start (ext-parallel's runtimes call ts_resource() and php_request_startup() on a
 * thread of their own, with or without worker.threads) does it when its request starts,
 * from the SAPI's activate hook (fpm_php_activate_thread()), the first moment the
 * thread runs for FPM: without it such a thread would run with php.ini's values,
 * outside open_basedir and with disable_functions empty.
 */
static struct fpm_php_thread_ini_s {
	char *name;
	char *value;
	int mode;
} *thread_ini = NULL;
static size_t thread_ini_count = 0;
/* the settings are kept (set once in the child, before any other thread exists) */
static bool thread_ini_kept = false;
/* the calling thread has the pool's settings; false for a thread that FPM did not start, until it runs a request */
ZEND_TLS bool thread_ini_applied = false;
/* the calling thread is given the settings by fpm_php_apply_thread_ini(), not the main thread */
ZEND_TLS bool thread_ini_applying = false;
#endif

static int fpm_php_zend_ini_alter_master(char *name, int name_length, char *new_value, int new_value_length, int mode, int stage) /* {{{ */
{
	zend_ini_entry *ini_entry;
	zend_string *duplicate;

	if ((ini_entry = zend_hash_str_find_ptr(EG(ini_directives), name, name_length)) == NULL) {
		return FAILURE;
	}

	duplicate = zend_string_init(new_value, new_value_length, 1);

	if (!ini_entry->on_modify
			|| ini_entry->on_modify(ini_entry, duplicate,
				ini_entry->mh_arg1, ini_entry->mh_arg2, ini_entry->mh_arg3, stage) == SUCCESS) {
#ifdef ZTS
		zend_string *previous = ini_entry->value;
#endif

		ini_entry->value = duplicate;
#ifdef ZTS
		/* Every thread owns the values of its ini entries (copy_ini_entry()), and this runs again
		 * for each thread an extension starts: release the one that was replaced, or each
		 * ext-parallel runtime leaks a string per setting of the pool. In a process without
		 * threads the value may be shared with the configuration, which is applied once. */
		if (previous && !ZSTR_IS_INTERNED(previous)) {
			GC_MAKE_PERSISTENT_LOCAL(previous);
			zend_string_release_ex(previous, 1);
		}
#endif
		/* when mode == ZEND_INI_USER keep unchanged to allow ZEND_INI_PERDIR (.user.ini) */
		if (mode == ZEND_INI_SYSTEM) {
			ini_entry->modifiable = mode;
		}
	} else {
		/* The string wasn't installed and won't be shared, it's safe to drop. */
		GC_MAKE_PERSISTENT_LOCAL(duplicate);
		zend_string_release_ex(duplicate, 1);
	}

	return SUCCESS;
}
/* }}} */

#define FPM_PHP_INI_ALTERING_ERROR   -1
#define FPM_PHP_INI_APPLIED          1
#define FPM_PHP_INI_EXTENSION_FAILED 0
#define FPM_PHP_INI_EXTENSION_LOADED 2

int fpm_php_apply_defines_ex(struct key_value_s *kv, int mode) /* {{{ */
{

	char *name = kv->key;
	char *value = kv->value;
	int name_len = strlen(name);
	int value_len = strlen(value);

	if (!strcmp(name, "extension") && *value) {
		zend_interned_strings_switch_storage(0);

#if ZEND_RC_DEBUG
		bool orig_rc_debug = zend_rc_debug;
		/* Loading extensions after php_module_startup() breaks some invariants.
		 * For instance, it will update the refcount of persistent strings,
		 * which is normally not allowed at this stage. */
		zend_rc_debug = false;
#endif

		zend_result loaded = php_load_extension(value, MODULE_PERSISTENT, true);

#if ZEND_RC_DEBUG
		zend_rc_debug = orig_rc_debug;
#endif

		zend_interned_strings_switch_storage(1);
		return loaded == SUCCESS ? FPM_PHP_INI_EXTENSION_LOADED : FPM_PHP_INI_EXTENSION_FAILED;
	}

	if (fpm_php_zend_ini_alter_master(name, name_len, value, value_len, mode, PHP_INI_STAGE_ACTIVATE) == FAILURE) {
		return FPM_PHP_INI_ALTERING_ERROR;
	}

	if (!strcmp(name, "disable_functions") && *value) {
#ifdef ZTS
		/* The function table of a thread holds the very structures the process wide table and
		 * the tables of the other threads hold (see compiler_globals_ctor()). This runs after the
		 * startup, so deleting an entry must not destroy the function: the process wide table
		 * still has it, and so has every thread that starts later (ext-parallel's runtimes do,
		 * with or without worker.threads). Remove the entry from this table only. */
		dtor_func_t destructor = CG(function_table)->pDestructor;

		CG(function_table)->pDestructor = NULL;
		zend_disable_functions(value);
		CG(function_table)->pDestructor = destructor;
		return FPM_PHP_INI_APPLIED;
#else
		zend_disable_functions(value);
		return FPM_PHP_INI_APPLIED;
#endif
	}

	return FPM_PHP_INI_APPLIED;
}
/* }}} */

static int fpm_php_apply_defines(struct fpm_worker_pool_s *wp) /* {{{ */
{
	struct key_value_s *kv;
	int apply_result;
	bool extension_loaded = false;

	for (kv = wp->config->php_values; kv; kv = kv->next) {
		apply_result = fpm_php_apply_defines_ex(kv, ZEND_INI_USER);
		if (apply_result == FPM_PHP_INI_ALTERING_ERROR) {
			zlog(ZLOG_ERROR, "Unable to set php_value '%s'", kv->key);
		} else if (apply_result == FPM_PHP_INI_EXTENSION_LOADED) {
			extension_loaded = true;
		}
	}

	for (kv = wp->config->php_admin_values; kv; kv = kv->next) {
		apply_result = fpm_php_apply_defines_ex(kv, ZEND_INI_SYSTEM);
		if (apply_result == FPM_PHP_INI_ALTERING_ERROR) {
			zlog(ZLOG_ERROR, "Unable to set php_admin_value '%s'", kv->key);
		} else if (apply_result == FPM_PHP_INI_EXTENSION_LOADED) {
			extension_loaded = true;
		}
	}

	if (extension_loaded) {
		zend_collect_module_handlers();
	}

	return 0;
}
/* }}} */

#ifdef ZTS
static int fpm_php_keep_thread_ini(struct fpm_worker_pool_s *wp)
{
	size_t count = 0;
	struct key_value_s *kv;

	for (kv = wp->config->php_values; kv; kv = kv->next) {
		count++;
	}
	for (kv = wp->config->php_admin_values; kv; kv = kv->next) {
		count++;
	}
	thread_ini_kept = true;
	if (count == 0) {
		return 0;
	}

	thread_ini = calloc(count, sizeof(*thread_ini));
	if (!thread_ini) {
		return -1;
	}

	for (int pass = 0; pass < 2; pass++) {
		for (kv = pass == 0 ? wp->config->php_values : wp->config->php_admin_values; kv; kv = kv->next) {
			if (!strcmp(kv->key, "extension")) {
				/* loaded once by the main thread into the process (refused with worker.threads > 1) */
				continue;
			}
			thread_ini[thread_ini_count].name = strdup(kv->key);
			thread_ini[thread_ini_count].value = strdup(kv->value);
			thread_ini[thread_ini_count].mode = pass == 0 ? ZEND_INI_USER : ZEND_INI_SYSTEM;
			if (!thread_ini[thread_ini_count].name || !thread_ini[thread_ini_count].value) {
				return -1;
			}
			thread_ini_count++;
		}
	}

	return 0;
}

/* Applies the pool's settings to the calling thread, as fpm_php_apply_defines() did for the main thread. */
void fpm_php_apply_thread_ini(void)
{
	thread_ini_applying = true;
	for (size_t i = 0; i < thread_ini_count; i++) {
		struct key_value_s kv = {NULL, thread_ini[i].name, thread_ini[i].value};

		/* a setting that cannot be applied was reported once, by the main thread */
		fpm_php_apply_defines_ex(&kv, thread_ini[i].mode);
	}
	thread_ini_applying = false;
	thread_ini_applied = true;
}

/* The SAPI's activate hook, at the start of every request of every thread of the child. */
void fpm_php_activate_thread(void)
{
	if (!thread_ini_applied && thread_ini_kept) {
		fpm_php_apply_thread_ini();
	}
}
#else
void fpm_php_activate_thread(void)
{
}

void fpm_php_apply_thread_ini(void)
{
}
#endif

static int fpm_php_set_allowed_clients(struct fpm_worker_pool_s *wp) /* {{{ */
{
	if (wp->listen_address_domain == FPM_AF_INET) {
		fcgi_set_allowed_clients(wp->config->listen_allowed_clients);
	}
	return 0;
}
/* }}} */

#if 0 /* Comment out this non used function. It could be used later. */
static int fpm_php_set_fcgi_mgmt_vars(struct fpm_worker_pool_s *wp) /* {{{ */
{
	char max_workers[10 + 1]; /* 4294967295 */
	int len;

	len = snprintf(max_workers, sizeof(max_workers), "%u", (unsigned int) wp->config->pm_max_children);

	fcgi_set_mgmt_var("FCGI_MAX_CONNS", sizeof("FCGI_MAX_CONNS")-1, max_workers, len);
	fcgi_set_mgmt_var("FCGI_MAX_REQS",  sizeof("FCGI_MAX_REQS")-1,  max_workers, len);
	return 0;
}
/* }}} */
#endif

char *fpm_php_script_filename(void)
{
	return SG(request_info).path_translated;
}

char *fpm_php_request_uri(void)
{
	return (char *) SG(request_info).request_uri;
}

char *fpm_php_request_method(void)
{
	return (char *) SG(request_info).request_method;
}

char *fpm_php_query_string(void)
{
	return SG(request_info).query_string;
}

char *fpm_php_auth_user(void)
{
	return SG(request_info).auth_user;
}

size_t fpm_php_content_length(void)
{
	return SG(request_info).content_length;
}

static void fpm_php_cleanup(int which, void *arg) /* {{{ */
{
	php_module_shutdown();
	sapi_shutdown();
	if (limit_extensions) {
		fpm_worker_pool_free_limit_extensions(limit_extensions);
	}
}
/* }}} */

void fpm_php_soft_quit(void)
{
	fcgi_terminate();
}

int fpm_php_init_main(void)
{
	if (0 > fpm_cleanup_add(FPM_CLEANUP_PARENT, fpm_php_cleanup, 0)) {
		return -1;
	}
	return 0;
}

int fpm_php_worker_blocking_warning(void)
{
	return worker_blocking_warning;
}

int fpm_php_worker_terminate_timeout(void)
{
	return worker_terminate_timeout;
}

int fpm_php_worker_concurrency(void)
{
	return worker_concurrency;
}

int fpm_php_worker_threads(void)
{
	return worker_threads;
}

const char *fpm_php_worker_script(void)
{
	return worker_script;
}

bool fpm_php_worker_pool_is_concurrent(const struct fpm_worker_pool_s *wp)
{
	return wp->config->worker_script && *wp->config->worker_script && wp->config->worker_concurrency > 1;
}

int fpm_php_init_child(struct fpm_worker_pool_s *wp) /* {{{ */
{
	if (wp->config->worker_script && *wp->config->worker_script) {
		/* the pool configuration is freed in the child */
		worker_script = strdup(wp->config->worker_script);
		if (!worker_script) {
			return -1;
		}
		/* the limits of the settings were checked when the configuration was read */
		if (fpm_php_worker_pool_is_concurrent(wp)) {
			worker_concurrency = wp->config->worker_concurrency;
			worker_terminate_timeout = wp->config->request_terminate_timeout;
			worker_blocking_warning = wp->config->worker_blocking_warning_ms;
		}
		if (wp->config->worker_threads > 1) {
			worker_threads = wp->config->worker_threads;
		}
		if (wp->config->worker_max_helper_threads > 0) {
			/* helper threads for calls that cannot be polled (name lookups, files); see main/php_offload.h */
			php_offload_set_max_threads(wp->config->worker_max_helper_threads);
		}
	}

#ifdef ZTS
	if (0 > fpm_php_keep_thread_ini(wp)) {
		return -1;
	}
#endif

	if (0 > fpm_php_apply_defines(wp) ||
		0 > fpm_php_set_allowed_clients(wp)) {
		return -1;
	}
#ifdef ZTS
	/* the main thread has just been given them */
	thread_ini_applied = true;
#endif

	if (wp->limit_extensions) {
		/* Take ownership of limit_extensions. */
		limit_extensions = wp->limit_extensions;
		wp->limit_extensions = NULL;
	}

	php_child_init();

	return 0;
}
/* }}} */

int fpm_php_limit_extensions(char *path) /* {{{ */
{
	char **p;
	size_t path_len;

	if (!path || !limit_extensions) {
		return 0; /* allowed by default */
	}

	p = limit_extensions;
	path_len = strlen(path);
	while (p && *p) {
		size_t ext_len = strlen(*p);
		if (path_len > ext_len) {
			char *path_ext = path + path_len - ext_len;
			if (strcmp(*p, path_ext) == 0) {
				return 0; /* allow as the extension has been found */
			}
		}
		p++;
	}


	zlog(ZLOG_NOTICE, "Access to the script '%s' has been denied (see security.limit_extensions)", path);
	return 1; /* extension not found: not allowed  */
}
/* }}} */

bool fpm_php_is_key_in_table(zend_string *table, const char *key, size_t key_len) /* {{{ */
{
	zval *data;
	zend_string *str;

	ZEND_ASSERT(table);
	ZEND_ASSERT(key);

	/* inspired from ext/standard/info.c */

	zend_is_auto_global(table);

	/* find the table and ensure it's an array */
	data = zend_hash_find(&EG(symbol_table), table);
	if (!data || Z_TYPE_P(data) != IS_ARRAY) {
		return NULL;
	}

	ZEND_HASH_FOREACH_STR_KEY(Z_ARRVAL_P(data), str) {
		if (str && zend_string_equals_cstr(str, key, key_len)) {
			return true;
		}
	} ZEND_HASH_FOREACH_END();

	return false;
}
/* }}} */
