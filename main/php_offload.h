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
 * thread while the calling request is suspended, and this returns once fn has
 * finished. Anywhere else fn simply runs in the caller.
 *
 * Because fn may run on another thread it must only use plain C: arguments in
 * "arg", the C library and system calls. It must not call the Zend allocator
 * (emalloc, zend_string, ...), raise errors, or touch any engine or extension
 * globals. Memory it reads or writes through "arg" is the caller's and stays
 * valid for the whole call. */
PHPAPI void php_offload_run(php_offload_fn fn, void *arg);


#ifndef PHP_WIN32
# include <sys/types.h>
#endif

/* The most helper threads that may be started (default 4). Threads are started
PHPAPI void php_offload_set_max_threads(unsigned int max);

#endif
