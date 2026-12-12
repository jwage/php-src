/*
   +----------------------------------------------------------------------+
   | Copyright (c) The PHP Group                                          |
   +----------------------------------------------------------------------+
   | This source file is subject to version 3.01 of the PHP license,      |
   | that is bundled with this package in the file LICENSE, and is        |
   | available through the world-wide-web at the following url:           |
   | https://www.php.net/license/3_01.txt                                 |
   | If you did not receive a copy of the PHP license and are unable to   |
   | obtain it through the world-wide-web, please send a note to          |
   | license@php.net so we can mail you a copy immediately.               |
   +----------------------------------------------------------------------+
*/

#ifndef PHP_OFFLOAD_H
#define PHP_OFFLOAD_H

#include "php.h"

typedef void (*php_offload_fn)(void *arg);

/* Runs fn(arg) so that it does not hold up other requests.
 *
 * Where requests are interleaved (php_io_wait_can_yield()), fn runs on a helper
 * thread while the calling request is suspended, and this returns once fn has
 * finished. Anywhere else fn simply runs in the caller.
 *
 * Because fn may run on another thread it must only use plain C: arguments in
 * "arg", the C library and system calls. It must not call the Zend allocator
 * (emalloc, zend_string, ...), raise errors, or touch any engine or extension
 * globals. Memory it reads or writes through "arg" is the caller's and stays
 * valid for the whole call. */
PHPAPI void php_offload_run(php_offload_fn fn, void *arg);

/* Like php_offload_run(), but fn works on a private copy of the "size" bytes at
 * "arg", which are copied back when it has finished. Use it for a call that can
 * wait for a long time: if the request is torn down meanwhile, nothing waits for
 * the helper thread, it finishes on its own and frees the copy. "abandon" (may be
 * NULL) is then called on the copy, on the helper thread, to release what fn
 * produced (descriptors, memory from malloc). The copy must hold no pointer into
 * the request's memory that fn uses, so bounce buffers are copied in "size". */
PHPAPI void php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon);

/* flock() that lets other requests run while it waits for the lock: it tries
 * without blocking and, while the lock is taken, pauses through the IO wait
 * hook and tries again. It holds no helper thread. Same result and errno as
 * flock(). */
PHPAPI int php_flock_yielding(int fd, int operation);

#ifndef PHP_WIN32
# include <sys/types.h>
/* waitpid() that lets other requests run while it waits for the child (polls
 * with WNOHANG and pauses through the IO wait hook, no helper thread). */
PHPAPI pid_t php_waitpid_yielding(pid_t pid, int *status, int options);
#endif

/* The most helper threads that may be started (default 4). Threads are started
 * on first use, in the process that calls php_offload_run(), never before.
 * The pool is process wide and shared by all PHP threads: set the size once,
 * before the PHP threads start (a debug build asserts when it is changed after
 * helper threads exist). flock and waitpid poll through the IO wait hook and
 * hold no helper thread. */
PHPAPI void php_offload_set_max_threads(unsigned int max);

#endif
