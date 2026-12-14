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

#ifndef PHP_IO_SELECT_H
#define PHP_IO_SELECT_H

#include "php.h"
#include "php_network.h"

BEGIN_EXTERN_C()

#ifndef PHP_WIN32
/* select() on the descriptors in the sets, as an Any operation of Poll members and a Timer for
 * the timeout, so that a provider can run other work while the caller waits. Only for a caller
 * that found a provider installed (php_io_hooks_active()): without one the caller keeps the
 * select() it always made.
 *
 * Returns like select(): the number of bits set in the sets on return (counted per set), 0 on
 * timeout with every set cleared, -1 with errno at an error. EINTR is an interrupted wait; the
 * errors of the poll backend come back as they are. -1 with ECANCELED and EG(exception) set means
 * the wait was cancelled: the exception is the report, and the caller must not raise a warning.
 *
 * nfds is the highest descriptor plus one, as for select(); each set is a bitset of at least that
 * many bits (php_growable_fd_set), and may be NULL. A provider that wakes with nothing ready is a
 * wakeup, not a timeout: the call waits until tv has passed. NULL tv waits without limit. */
PHPAPI int php_select_yielding(php_socket_t nfds, fd_set *rfds, fd_set *wfds, fd_set *efds,
		const struct timeval *tv);
#endif

END_EXTERN_C()

#endif /* PHP_IO_SELECT_H */
