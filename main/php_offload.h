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

#ifndef PHP_OFFLOAD_H
#define PHP_OFFLOAD_H

#include "php.h"
#include "php_io_hooks_ext.h"

typedef void (*php_offload_fn)(void *arg);

/* Runs fn(arg) so that it does not hold up other requests.
 *
 * Where requests are interleaved (php_io_can_yield()), fn runs on a helper
 * thread while the calling request is suspended, and this returns once fn has
 * finished. Anywhere else fn simply runs in the caller.
 *
 * Because fn may run on another thread it must only use plain C: arguments in
 * "arg", the C library and system calls. It must not call the Zend allocator
 * (emalloc, zend_string, ...), raise errors, or touch any engine or extension
 * globals. Memory it reads or writes through "arg" is the caller's and stays
 * valid for the whole call.
 *
 * Returns true when fn has run to completion. Returns false when the wait was
 * cancelled (the request is being torn down, see php_io_can_yield() and php_io_poll() in php_io_hooks.h):
 * an exception is pending, the caller must clean up what it holds and return
 * failure at once, without reading what fn was to produce (fn may still be
 * running, and "arg" may be read by it until the caller returns: for this
 * function the call waits for it, the job being on the caller's stack). */
PHPAPI bool php_offload_run(php_offload_fn fn, void *arg);

/* Like php_offload_run(), but fn works on a private copy of the "size" bytes at
 * "arg", which are copied back when it has finished. Use it for a call that can
 * wait for a long time: if the request is torn down meanwhile, nothing waits for
 * the helper thread, it finishes on its own and frees the copy.
 *
 * "abandon" (may be NULL) is called on the copy, once, when the request is torn
 * down (the provider cancels the wait) before the caller has taken the result,
 * to release what fn produced (descriptors, memory from malloc) or to undo what
 * the caller prepared in the copy. It is never called after a result that was
 * taken, never at the same time as fn, and it works on the copy only. Which
 * thread calls it depends on how far the job got:
 *  - fn never started (no helper thread was free, the job is withdrawn): the
 *    calling thread, and fn does not run at all. The copy is exactly what the
 *    caller passed in, so "abandon" must cope with fields fn never filled in;
 *  - fn is running: the helper thread, as soon as fn returns;
 *  - fn has finished but the result was not taken: the calling thread.
 * Like fn, "abandon" must use plain C only (see above): it may run on a thread
 * that has no Zend memory manager. The copy must hold no pointer into the
 * request's memory that fn uses, so bounce buffers are copied in "size".
 *
 * Returns true when fn has run to completion and the copy is back in "arg", false
 * when the wait was cancelled: an exception is pending, "arg" is not changed, and
 * the callback "abandon" takes care of what fn produced. The caller returns failure
 * at once and must not release what "abandon" releases. */
PHPAPI bool php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon);

/* flock() that lets other requests run while it waits for the lock: it tries
 * without blocking and, while the lock is taken, pauses through the IO provider
 * (a TIMER operation) and tries again. It holds no helper thread. Same result and errno as
 * flock(); -1 with errno ECANCELED and an exception pending when the wait was
 * cancelled (see php_io_failed_by_exception()). */
PHPAPI int php_flock_yielding(int fd, int operation);

#ifndef PHP_WIN32
# include <sys/types.h>
/* waitpid() that lets other requests run while it waits for the child (polls
 * with WNOHANG and pauses through the provider, no helper thread). -1 with
 * errno ECANCELED and an exception pending when the wait was cancelled. */
PHPAPI pid_t php_waitpid_yielding(pid_t pid, int *status, int options);
#endif

/* The most helper threads that may be started (default 4). Threads are started
 * on first use, in the process that calls php_offload_run(), never before.
 * The pool is process wide and shared by all PHP threads: set the size once,
 * before the PHP threads start (a debug build asserts when it is changed after
 * helper threads exist). flock and waitpid poll through the provider and
 * hold no helper thread. */
PHPAPI void php_offload_set_max_threads(unsigned int max);

#endif
