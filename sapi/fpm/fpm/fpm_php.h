	/* (c) 2007,2008 Andrei Nigmatulin */

#ifndef FPM_PHP_H
#define FPM_PHP_H 1

#include <TSRM.h>

#include "php.h"
#include "build-defs.h" /* for PHP_ defines */
#include "fpm/fpm_conf.h"

#define FPM_PHP_INI_TO_EXPAND \
	{ \
		"error_log", \
		"extension_dir", \
		"sendmail_path", \
		"session.cookie_path", \
		"session_pgsql.sem_file_name", \
		"soap.wsdl_cache_dir", \
		"uploadprogress.file.filename_template", \
		"xdebug.output_dir", \
		"xdebug.profiler_output_dir", \
		"xdebug.trace_output_dir", \
		"xmms.path", \
		"axis2.client_home", \
		"blenc.key_file", \
		"coin_acceptor.device", \
		NULL \
	}

struct fpm_worker_pool_s;

int fpm_php_init_child(struct fpm_worker_pool_s *wp);
/* True for a pool that runs a worker script and several requests at once in each child. For the
 * master, which reads the pool's configuration. */
bool fpm_php_worker_pool_is_concurrent(const struct fpm_worker_pool_s *wp);
/* What the child was told, see fpm_php_init_child() */
const char *fpm_php_worker_script(void);
int fpm_php_worker_concurrency(void);
/* PHP threads per child, 1 unless worker.threads is set (ZTS only) */
int fpm_php_worker_threads(void);
/* request_terminate_timeout of a pool whose child serves requests concurrently, which
 * enforces it per request itself; 0 otherwise */
int fpm_php_worker_terminate_timeout(void);
int fpm_php_worker_blocking_warning(void);
char *fpm_php_script_filename(void);
char *fpm_php_request_uri(void);
char *fpm_php_request_method(void);
char *fpm_php_query_string(void);
char *fpm_php_auth_user(void);
size_t fpm_php_content_length(void);
void fpm_php_soft_quit(void);
int fpm_php_init_main(void);
int fpm_php_apply_defines_ex(struct key_value_s *kv, int mode);
/* worker.threads: applies the pool's php_value, php_admin_value and disable_functions to the calling thread */
void fpm_php_apply_thread_ini(void);
/* the SAPI's activate hook: gives a thread FPM did not start (ext-parallel's) the pool's settings, once, when its request starts */
void fpm_php_activate_thread(void);
int fpm_php_limit_extensions(char *path);
bool fpm_php_is_key_in_table(zend_string *table, const char *key, size_t key_len);

#endif
