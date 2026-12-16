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

#ifndef PHP_IO_HOOKS_EXT_H
#define PHP_IO_HOOKS_EXT_H

/* ADDITIONS to the IO hooks API of php/php-src#23997 (main/php_io_hooks.h). Nothing in this file,
 * main/io/php_io_hooks_ext.c, main/php_offload.h or main/offload.c is part of that PR: they are kept
 * apart so that it is plain what would not be upstream. The structs of the PR are not touched: a
 * provider that wants the additions embeds the PR's php_io_hooks as before and registers through
 * php_io_hooks_ext_register() instead of php_io_hooks_register().
 *
 * What they add:
 *  - php_io_can_yield(): "can the code that is about to wait give way here, now?" The PR has only
 *    php_io_hooks_active() (a provider is installed). A call site that picks a different strategy
 *    when it can suspend (a client library driven through its non-blocking interface, a blocking C
 *    call handed to a helper thread, persistent connections refused because another request would
 *    reuse them while this one waits) needs the stronger question: a provider can be installed and
 *    still unable to suspend the current code (a thread outside a request, the provider's own add,
 *    remove or dtor, a context it cannot park).
 *  - php_io_hooks_owner(): the label of the installed provider, for messages.
 *  - the helper thread pool (main/php_offload.h) is built on these.
 *
 * Lifetime. Nothing here assumes the provider is per request. The state is per thread (like
 * FG(io_hooks), which is per thread under ZTS) and is validated against the provider that is
 * installed at the time of the query, so a provider that went away at RSHUTDOWN, was replaced, or was
 * installed plainly without the additions simply reads as "cannot yield". The intended extension
 * point for a provider that survives the end of the request (a SAPI or worker that installs its
 * provider once and serves several requests from it) is the flag below. It is reserved and refused
 * today: the core clears FG(io_hooks) in RINIT and unregisters it in RSHUTDOWN
 * (php_io_hooks_request_shutdown()), and a worker is a single engine request in which the provider
 * can be installed from the worker's own entry, so no change to the core is needed. If one is
 * needed later, php_io_hooks_request_shutdown() skips an installed provider carrying the flag, and
 * RINIT leaves it; php_io_can_yield() already answers per installed provider and needs no change. */

#include "php.h"
#include "php_io_hooks.h"

/* Reserved: the provider is not unregistered at the end of the request. php_io_hooks_ext_register()
 * fails with it today. */
#define PHP_IO_HOOKS_EXT_F_PERSISTENT 0x01

typedef struct _php_io_hooks_ext_ops {
	/* The ops of php_io_hooks; the provider's php_io_hooks.ops points at this member */
	php_io_hooks_ops base;
	/* May be NULL (then: yes unless a fiber switch is blocked). Whether the current context can be
	 * parked by the provider: the caller's own stack can be suspended and the provider will resume it.
	 * Called in the thread that asks, must be cheap, must not suspend or call into PHP. */
	bool (*can_yield)(php_io_hooks *hooks);
	/* A label for messages and tests, never NULL; stays valid while the provider is installed */
	const char *owner;
	uint32_t ext_flags; /* PHP_IO_HOOKS_EXT_F_* */
} php_io_hooks_ext_ops;

/* Like php_io_hooks_register() for a provider whose hooks->ops is &ext_ops->base. Same failure
 * rules (a provider is installed, or the provider's add, remove or dtor is running). */
PHPAPI zend_result php_io_hooks_ext_register(php_io_hooks *hooks, const php_io_hooks_ext_ops *ext_ops);

/* Uninstalls the provider whatever registered it (same as php_io_hooks_register(NULL)) */
PHPAPI zend_result php_io_hooks_ext_unregister(void);

/* True when a provider registered through php_io_hooks_ext_register() is installed in this thread
 * and can suspend the caller now. False without a provider, for a provider installed plainly (the
 * additions know nothing about it), and while a fiber switch is blocked (no provider's add, remove
 * or dtor can suspend). The call sites of the additions branches gate on it where they would
 * otherwise gate on php_io_hooks_active(). */
PHPAPI bool php_io_can_yield(void);

/* The label of the installed provider when it was registered through the additions, else NULL */
PHPAPI const char *php_io_hooks_owner(void);

/* True for the failure of a wrapper or of php_io_run() that the exception reports: ECANCELED with an
 * exception pending (php_io_hooks.h). Read right after the call, before anything changes errno.
 * Do not retry, do not treat it as a timeout, do not raise an error of your own. */
static zend_always_inline bool php_io_failed_by_exception(int result)
{
	return result < 0 && errno == ECANCELED && EG(exception) != NULL;
}

#endif
