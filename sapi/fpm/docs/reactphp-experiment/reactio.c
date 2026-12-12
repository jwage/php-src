/* Test extension: routes php_io_wait_handler to a userland callable (a ReactPHP scheduler).
 * The callable receives array<int,array{0:int,1:int}> of [fd, events] and a timeout in ms and
 * returns the revents per entry. Outside a fiber, or with no callable set, it just polls. */
#include "php.h"
#include "ext/standard/info.h"
#include "main/php_network.h"
#include "zend_fibers.h"
#include <poll.h>

static zend_fcall_info fci;
static zend_fcall_info_cache fcc;
static bool have_cb = false;
static php_io_wait_func previous = NULL;

static int reactio_wait(struct pollfd *fds, unsigned int nfds, int timeout_ms)
{
	if (!have_cb || EG(active_fiber) == NULL || EG(exception)) {
		return poll(fds, nfds, timeout_ms);
	}

	zval args[2], ret;
	array_init_size(&args[0], nfds);
	for (unsigned int i = 0; i < nfds; i++) {
		zval pair;
		array_init_size(&pair, 2);
		add_next_index_long(&pair, fds[i].fd);
		add_next_index_long(&pair, fds[i].events);
		add_next_index_zval(&args[0], &pair);
	}
	ZVAL_LONG(&args[1], timeout_ms);

	fci.retval = &ret;
	fci.params = args;
	fci.param_count = 2;
	ZVAL_UNDEF(&ret);
	int rc = zend_call_function(&fci, &fcc);
	zval_ptr_dtor(&args[0]);
	if (rc == FAILURE || EG(exception) || Z_TYPE(ret) != IS_ARRAY) {
		zval_ptr_dtor(&ret);
		return -1;
	}

	int ready = 0;
	unsigned int i = 0;
	zval *v;
	ZEND_HASH_FOREACH_VAL(Z_ARRVAL(ret), v) {
		if (i < nfds) {
			fds[i].revents = (short) zval_get_long(v);
			if (fds[i].revents) {
				ready++;
			}
		}
		i++;
	} ZEND_HASH_FOREACH_END();
	zval_ptr_dtor(&ret);
	return ready;
}

PHP_FUNCTION(reactio_set_handler)
{
	zend_fcall_info nfci = empty_fcall_info;
	zend_fcall_info_cache nfcc = empty_fcall_info_cache;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_FUNC_OR_NULL(nfci, nfcc)
	ZEND_PARSE_PARAMETERS_END();

	if (have_cb) {
		zval_ptr_dtor(&fci.function_name);
		have_cb = false;
	}
	if (nfci.size) {
		fci = nfci;
		fcc = nfcc;
		Z_TRY_ADDREF(fci.function_name);
		have_cb = true;
		php_io_wait_handler = reactio_wait;
	} else {
		php_io_wait_handler = previous;
	}
}

ZEND_BEGIN_ARG_INFO_EX(arginfo_set, 0, 0, 1)
	ZEND_ARG_INFO(0, handler)
ZEND_END_ARG_INFO()

static const zend_function_entry funcs[] = {
	PHP_FE(reactio_set_handler, arginfo_set)
	PHP_FE_END
};

PHP_MINIT_FUNCTION(reactio)
{
	previous = php_io_wait_handler;
	return SUCCESS;
}

zend_module_entry reactio_module_entry = {
	STANDARD_MODULE_HEADER, "reactio", funcs, PHP_MINIT(reactio), NULL, NULL, NULL, NULL, "0.1", STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(reactio)
