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

/* Additions to the IO hooks API, see main/php_io_hooks_ext.h */

#include "php.h"
#include "php_io_hooks_ext.h"
#include "zend_fibers.h"

/* What the additions know about this thread's provider. It is only believed while the provider
 * that is installed is the one recorded (same php_io_hooks, same ops table), so a record left over
 * from a provider that was uninstalled or cleared at RSHUTDOWN is harmless: the installed one is then
 * NULL or another, and the answer is "no". The same ops table means the same provider type, so the
 * ext_ops of a stale record fit a later plain registration of that type too. */
typedef struct {
	const php_io_hooks *hooks;
	const php_io_hooks_ext_ops *ext_ops;
} php_io_hooks_ext_record;

ZEND_TLS php_io_hooks_ext_record php_io_ext_record;

PHPAPI zend_result php_io_hooks_ext_register(php_io_hooks *hooks, const php_io_hooks_ext_ops *ext_ops)
{
	ZEND_ASSERT(hooks != NULL && ext_ops != NULL && ext_ops->owner != NULL);
	ZEND_ASSERT(hooks->ops == &ext_ops->base);

	if (hooks->ops != &ext_ops->base || (ext_ops->ext_flags & PHP_IO_HOOKS_EXT_F_PERSISTENT)) {
		return FAILURE;
	}
	if (php_io_hooks_register(hooks) == FAILURE) {
		return FAILURE;
	}
	php_io_ext_record.hooks = hooks;
	php_io_ext_record.ext_ops = ext_ops;
	return SUCCESS;
}

PHPAPI zend_result php_io_hooks_ext_unregister(void)
{
	zend_result rc = php_io_hooks_register(NULL);

	if (rc == SUCCESS) {
		php_io_ext_record.hooks = NULL;
		php_io_ext_record.ext_ops = NULL;
	}
	return rc;
}

static const php_io_hooks_ext_ops *php_io_hooks_ext_current(php_io_hooks **hooks)
{
	php_io_hooks *current = php_io_hooks_current();

	if (current == NULL || current != php_io_ext_record.hooks
			|| current->ops != &php_io_ext_record.ext_ops->base) {
		return NULL;
	}
	*hooks = current;
	return php_io_ext_record.ext_ops;
}

PHPAPI bool php_io_can_yield(void)
{
	php_io_hooks *hooks;
	const php_io_hooks_ext_ops *ext_ops = php_io_hooks_ext_current(&hooks);

	if (ext_ops == NULL) {
		return false;
	}
	/* The provider's add, remove and dtor run with fiber switches blocked: no suspending there */
	if (zend_fiber_switch_blocked()) {
		return false;
	}
	return ext_ops->can_yield == NULL || ext_ops->can_yield(hooks);
}

PHPAPI const char *php_io_hooks_owner(void)
{
	php_io_hooks *hooks;
	const php_io_hooks_ext_ops *ext_ops = php_io_hooks_ext_current(&hooks);

	return ext_ops ? ext_ops->owner : NULL;
}
