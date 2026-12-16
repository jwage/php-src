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
#include "php_network.h"
#include "php_io_hooks.h"
#include "php_io_select.h"

#ifndef PHP_WIN32

/* The sets are bitsets that may be longer than FD_SETSIZE (php_growable_fd_set): the macros of
 * <sys/select.h> must not touch a bit past it, so the words are read and written here */

static zend_always_inline bool select_isset(const fd_set *set, php_socket_t fd)
{
	return set && ((((const php_growable_fd_mask *) set)[fd / PHP_GROWABLE_FD_SET_WORD_BITS]
			>> (fd % PHP_GROWABLE_FD_SET_WORD_BITS)) & 1);
}

static zend_always_inline void select_add(fd_set *set, php_socket_t fd)
{
	((php_growable_fd_mask *) set)[fd / PHP_GROWABLE_FD_SET_WORD_BITS]
			|= (php_growable_fd_mask) (1UL << (fd % PHP_GROWABLE_FD_SET_WORD_BITS));
}

typedef struct {
	php_socket_t fd;
	uint32_t events;
} select_member;

/* The events of one descriptor asked by the sets */
static uint32_t select_events(php_socket_t fd, const fd_set *rfds, const fd_set *wfds,
		const fd_set *efds, bool priority)
{
	return (select_isset(rfds, fd) ? PHP_POLL_READ : 0)
			| (select_isset(wfds, fd) ? PHP_POLL_WRITE : 0)
			| (priority && select_isset(efds, fd) ? PHP_POLL_PRI : 0);
}

PHPAPI int php_select_yielding(php_socket_t nfds, fd_set *rfds, fd_set *wfds, fd_set *efds,
		const struct timeval *tv)
{
	const size_t set_size = PHP_GROWABLE_FD_SET_SIZE(nfds > 0 ? nfds : 1);
	fd_set *sets[3] = { rfds, wfds, efds };
	fd_set *saved[3] = { NULL, NULL, NULL };
	const bool zero_timeout = tv && tv->tv_sec == 0 && tv->tv_usec == 0;
	int ret;

	/* The syscall first: a select() that finds something ready, one that fails and one that does
	 * not wait are answered by it, and no operation is made for them. A select() that times out
	 * clears the sets, so what was asked is kept to build the operations from. */
	for (int i = 0; i < 3; i++) {
		if (sets[i]) {
			saved[i] = emalloc(set_size);
			memcpy(saved[i], sets[i], set_size);
		}
	}
	struct timeval zero = { 0, 0 };
	ret = select((int) nfds, rfds, wfds, efds, &zero);
	if (ret != 0 || zero_timeout) {
		goto out;
	}
	for (int i = 0; i < 3; i++) {
		if (sets[i]) {
			memcpy(sets[i], saved[i], set_size);
		}
	}

	const bool priority = php_poll_backend_supports_priority(PHP_POLL_BACKEND_AUTO);

	/* One member for each descriptor in the sets, not one for each number up to nfds */
	uint32_t n = 0;
	for (php_socket_t fd = 0; fd < nfds; fd++) {
		if (select_events(fd, rfds, wfds, efds, priority)) {
			n++;
		}
	}
	select_member *members = safe_emalloc(n ? n : 1, sizeof(*members), 0);
	n = 0;
	for (php_socket_t fd = 0; fd < nfds; fd++) {
		uint32_t events = select_events(fd, rfds, wfds, efds, priority);
		if (events) {
			members[n].fd = fd;
			members[n].events = events;
			n++;
		}
	}

	/* The deadline is the caller's: a provider that wakes early, with nothing ready, is woken
	 * and waits again, until the time given has passed */
	php_deadline dl = php_io_deadline_from_timeval(tv);
	const bool timed = !php_deadline_is_infinite(&dl);
	/* A wait without members or limit is the wait for ever select() makes of it */
	const uint32_t n_ops = n + (timed || n == 0 ? 1 : 0);
	php_io_op *ops = safe_emalloc(n_ops, sizeof(php_io_op), 0);
	php_io_op **op_ptrs = safe_emalloc(n_ops, sizeof(php_io_op *), 0);
	php_io_op_result *results = safe_emalloc(n_ops, sizeof(php_io_op_result), 0);

	for (;;) {
		for (uint32_t i = 0; i < n; i++) {
			php_io_op_poll(&ops[i], NULL, members[i].fd, members[i].events, php_io_deadline_infinite());
			op_ptrs[i] = &ops[i];
		}
		if (n_ops > n) {
			php_io_op_timer(&ops[n], dl);
			op_ptrs[n] = &ops[n];
		}

		php_io_op any;
		php_io_op_result any_result;
		php_io_op_any(&any, op_ptrs, n_ops, results);

		/* Right after the wait, before anything changes errno */
		if (php_io_run(&any, &any_result) == FAILURE) {
			/* Cancelled: the exception pending is the report */
			errno = ECANCELED;
			ret = -1;
			break;
		}
		if (any_result.status == PHP_IO_INTERRUPTED) {
			errno = EINTR;
			ret = -1;
			break;
		}

		ret = 0;
		for (int i = 0; i < 3; i++) {
			if (sets[i]) {
				memset(sets[i], 0, set_size);
			}
		}
		for (uint32_t i = 0; i < any.u.any.n_results; i++) {
			uint32_t index = results[i].index;

			if (index >= n || (results[i].status != PHP_IO_DONE && results[i].status != PHP_IO_READY)) {
				continue;
			}
			if (results[i].error) {
				/* The backend's failure, as select() reports one */
				errno = results[i].error;
				ret = -1;
				break;
			}

			const uint32_t revents = (uint32_t) results[i].res;
			const uint32_t asked = members[index].events;
			const php_socket_t fd = members[index].fd;

			/* Counted per set, as select() counts bits */
			if ((asked & PHP_POLL_READ) && (revents & (PHP_POLL_READ | PHP_POLL_HUP | PHP_POLL_ERROR))) {
				select_add(rfds, fd);
				ret++;
			}
			if ((asked & PHP_POLL_WRITE) && (revents & (PHP_POLL_WRITE | PHP_POLL_ERROR))) {
				select_add(wfds, fd);
				ret++;
			}
			if ((asked & PHP_POLL_PRI) && (revents & PHP_POLL_PRI)) {
				select_add(efds, fd);
				ret++;
			}
		}
		if (ret != 0) {
			if (ret < 0) {
				/* Whatever was set is not a result */
				for (int i = 0; i < 3; i++) {
					if (sets[i]) {
						memset(sets[i], 0, set_size);
					}
				}
			}
			break;
		}
		/* Nothing is ready: the time is up, or the wake-up was early */
		if (timed && php_io_deadline_remaining(&dl, zend_hrtime()) == 0) {
			break;
		}
	}

	efree(results);
	efree(op_ptrs);
	efree(ops);
	efree(members);
out:;
	const int saved_errno = errno;
	for (int i = 0; i < 3; i++) {
		if (saved[i]) {
			efree(saved[i]);
		}
	}
	errno = saved_errno;
	return ret;
}

#endif
