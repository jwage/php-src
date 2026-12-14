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

/* Harness for the additions to the IO hooks API: php_io_can_yield(), php_io_hooks_owner() and the helper
 * thread pool (main/php_io_hooks_ext.h, main/php_offload.h). A separate translation unit from
 * io_hooks.c, which belongs to the API of the PR.
 *
 * The provider registered here really waits: it polls the descriptor of a Poll operation and sleeps for
 * a Timer, in short slices, which is what a scheduler that suspends the caller does until its answer.
 * It can wake early (a wakeup is not a timeout), fail a wait, stop yielding, and cancel the next wait
 * with the unwind exception of exit(), the way a scheduler that tears a request down does.
 *
 * The state is thread local, like FG(io_hooks). POSIX only. */

#include "php_test.h"
#include "io_additions_arginfo.h"
#include "main/php_io_hooks.h"
#include "main/php_io_hooks_ext.h"
#include "main/php_offload.h"
#include "main/flock_compat.h"
#include "zend_exceptions.h"

#include <errno.h>
#include <fcntl.h>
#include <poll.h>
#include <pthread.h>
#include <stdatomic.h>
#include <string.h>
#include <time.h>
#include <unistd.h>
#include <sys/wait.h>

#define ZTA_SLICE_MS 5
/* How long a wait that was told to be cancelled lasts */
#define ZTA_CANCEL_AFTER_MS 30

typedef struct {
	php_io_hooks hooks;
	bool installed;
	bool yield;
	bool cancel_once;
	bool fail_poll;
	zend_long early_ms;
	uint32_t polls;
	uint32_t timers;
} zta_provider;

ZEND_TLS zta_provider zta;

static void zta_sleep_ms(long ms)
{
	struct timespec ts = {.tv_sec = ms / 1000, .tv_nsec = (ms % 1000) * 1000000L};

	while (nanosleep(&ts, &ts) != 0 && errno == EINTR) {}
}

static bool zta_expired(const php_deadline *dl)
{
	php_deadline copy = *dl;

	if (php_deadline_is_infinite(&copy)) {
		return false;
	}
	return copy.hrtime == 0 || php_io_deadline_remaining(&copy, zend_hrtime()) == 0;
}

static uint32_t zta_revents(short revents)
{
	uint32_t r = 0;

	if (revents & POLLIN) { r |= PHP_POLL_READ; }
	if (revents & POLLOUT) { r |= PHP_POLL_WRITE; }
	if (revents & POLLERR) { r |= PHP_POLL_ERROR; }
	if (revents & (POLLHUP | POLLNVAL)) { r |= PHP_POLL_HUP; }
	return r;
}

/* The provider's wait for a Poll or a Timer. Cancellation is the unwind exception and FAILURE, never
 * a bailout. */
static zend_result zta_wait(php_io_op *op, php_io_op_result *result)
{
	zend_hrtime_t start = zend_hrtime();
	struct pollfd pfd = {.fd = op->fd, .events = 0};

	if (op->type == PHP_IO_OP_POLL) {
		if (op->u.poll.events & PHP_POLL_READ) { pfd.events |= POLLIN; }
		if (op->u.poll.events & PHP_POLL_WRITE) { pfd.events |= POLLOUT; }
	}
	result->index = 0;
	result->res = 0;
	result->error = 0;

	if (zta.cancel_once) {
		/* the whole wait, whatever becomes ready meanwhile, then the unwind exception: what a
		 * scheduler does when the request that waits is torn down */
		zta_sleep_ms(ZTA_CANCEL_AFTER_MS);
		zta.cancel_once = false;
		zend_throw_unwind_exit();
		return FAILURE;
	}

	if (op->type == PHP_IO_OP_POLL && zta.fail_poll) {
		result->status = PHP_IO_DONE;
		result->error = EIO;
		return SUCCESS;
	}

	for (;;) {
		zend_hrtime_t elapsed_ms = (zend_hrtime() - start) / 1000000;

		if (op->type == PHP_IO_OP_POLL) {
			int n = poll(&pfd, 1, ZTA_SLICE_MS);
			if (n > 0) {
				result->status = PHP_IO_DONE;
				result->res = zta_revents(pfd.revents);
				return SUCCESS;
			}
			if (n < 0 && errno != EINTR) {
				result->status = PHP_IO_DONE;
				result->error = errno;
				return SUCCESS;
			}
			if (zta.early_ms > 0 && (zend_long) elapsed_ms >= zta.early_ms) {
				/* a wakeup before the deadline: the caller waits again */
				result->status = PHP_IO_TIMEOUT;
				return SUCCESS;
			}
		} else {
			zta_sleep_ms(ZTA_SLICE_MS);
		}
		if (zta_expired(&op->deadline)) {
			result->status = op->type == PHP_IO_OP_TIMER ? PHP_IO_DONE : PHP_IO_TIMEOUT;
			return SUCCESS;
		}
	}
}

static zend_result zta_run(php_io_hooks *hooks, php_io_op *op, php_io_op_result *result)
{
	switch (op->type) {
		case PHP_IO_OP_POLL:
			zta.polls++;
			return zta_wait(op, result);
		case PHP_IO_OP_TIMER:
			zta.timers++;
			return zta_wait(op, result);
		default:
			result->status = PHP_IO_UNSUPPORTED;
			return SUCCESS;
	}
}

static void zta_dtor(php_io_hooks *hooks)
{
	zta.installed = false;
}

static bool zta_can_yield(php_io_hooks *hooks)
{
	return zta.yield;
}

static const php_io_hooks_ext_ops zta_ops = {
	.base = {.run = zta_run, .add = NULL, .remove = NULL, .dtor = zta_dtor},
	.can_yield = zta_can_yield,
	.owner = "zend_test_additions",
	.ext_flags = 0,
};

static const php_io_hooks_ext_ops zta_persistent_ops = {
	.base = {.run = zta_run, .add = NULL, .remove = NULL, .dtor = NULL},
	.can_yield = NULL,
	.owner = "zend_test_persistent",
	.ext_flags = PHP_IO_HOOKS_EXT_F_PERSISTENT,
};

ZEND_FUNCTION(zend_test_ioa_provider_install)
{
	HashTable *options = NULL;
	zval *zv;

	ZEND_PARSE_PARAMETERS_START(0, 1)
		Z_PARAM_OPTIONAL
		Z_PARAM_ARRAY_HT(options)
	ZEND_PARSE_PARAMETERS_END();

	zta.hooks.ops = &zta_ops.base;
	zta.hooks.flags = 0;
	zta.yield = true;
	zta.cancel_once = false;
	zta.fail_poll = false;
	zta.early_ms = 0;
	zta.polls = zta.timers = 0;
	if (options) {
		if ((zv = zend_hash_str_find(options, ZEND_STRL("yield")))) {
			zta.yield = zend_is_true(zv);
		}
		if ((zv = zend_hash_str_find(options, ZEND_STRL("early_ms")))) {
			zta.early_ms = zval_get_long(zv);
		}
		if ((zv = zend_hash_str_find(options, ZEND_STRL("fail_poll")))) {
			zta.fail_poll = zend_is_true(zv);
		}
	}
	if (php_io_hooks_ext_register(&zta.hooks, &zta_ops) == FAILURE) {
		RETURN_FALSE;
	}
	zta.installed = true;
	RETURN_TRUE;
}

ZEND_FUNCTION(zend_test_ioa_provider_uninstall)
{
	ZEND_PARSE_PARAMETERS_NONE();

	if (!zta.installed || php_io_hooks_current() != &zta.hooks) {
		RETURN_FALSE;
	}
	RETURN_BOOL(php_io_hooks_ext_unregister() == SUCCESS);
}

ZEND_FUNCTION(zend_test_ioa_set_yield)
{
	bool yield;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_BOOL(yield)
	ZEND_PARSE_PARAMETERS_END();

	zta.yield = yield;
}

ZEND_FUNCTION(zend_test_ioa_cancel_once)
{
	ZEND_PARSE_PARAMETERS_NONE();

	zta.cancel_once = true;
}

ZEND_FUNCTION(zend_test_ioa_stats)
{
	ZEND_PARSE_PARAMETERS_NONE();

	array_init(return_value);
	add_assoc_long(return_value, "polls", zta.polls);
	add_assoc_long(return_value, "timers", zta.timers);
}

ZEND_FUNCTION(zend_test_ioa_can_yield)
{
	ZEND_PARSE_PARAMETERS_NONE();

	RETURN_BOOL(php_io_can_yield());
}

ZEND_FUNCTION(zend_test_ioa_owner)
{
	ZEND_PARSE_PARAMETERS_NONE();

	const char *owner = php_io_hooks_owner();

	if (owner) {
		RETURN_STRING(owner);
	}
	RETURN_NULL();
}

ZEND_FUNCTION(zend_test_ioa_register_persistent)
{
	ZEND_PARSE_PARAMETERS_NONE();

	/* A provider of its own, so that a refusal cannot be mistaken for "one is installed" */
	ZEND_TLS php_io_hooks persistent;
	persistent.ops = &zta_persistent_ops.base;
	persistent.flags = 0;
	RETURN_BOOL(php_io_hooks_ext_register(&persistent, &zta_persistent_ops) == SUCCESS);
}

/* Offload */

/* what php_offload_run() hands to its function: the time to wait, and where it ran */
typedef struct {
	long ms;
	pthread_t caller;
	bool other_thread;
} zta_offload_job;

static void zta_offload_nap(void *arg)
{
	zta_offload_job *job = arg;

	job->other_thread = !pthread_equal(pthread_self(), job->caller);
	zta_sleep_ms(job->ms);
}

ZEND_FUNCTION(zend_test_offload_sleep)
{
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	zta_offload_job job = {.ms = (long) ms, .caller = pthread_self(), .other_thread = false};

	if (!php_offload_run(zta_offload_nap, &job)) {
		RETURN_THROWS();
	}
	RETURN_BOOL(job.other_thread);
}

/* how many abandoned php_offload_run_copy() jobs the helper threads have cleaned up */
static atomic_int zta_offload_abandon_count = 0;

static void zta_offload_abandon(void *arg)
{
	atomic_fetch_add_explicit(&zta_offload_abandon_count, 1, memory_order_relaxed);
}

ZEND_FUNCTION(zend_test_offload_sleep_copy)
{
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	zta_offload_job job = {.ms = (long) ms, .caller = pthread_self(), .other_thread = false};

	if (!php_offload_run_copy(zta_offload_nap, &job, sizeof(job), zta_offload_abandon)) {
		RETURN_THROWS();
	}
	RETURN_BOOL(job.other_thread);
}

ZEND_FUNCTION(zend_test_offload_occupy)
{
	zend_long threads, ms;

	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_LONG(threads)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	/* start a job per helper thread and abandon it, as a request torn down would: the
	 * request goes on, the threads keep working */
	for (zend_long i = 0; i < threads; i++) {
		zta_offload_job job = {.ms = (long) ms, .caller = pthread_self(), .other_thread = false};

		zta.cancel_once = true;
		if (!php_offload_run_copy(zta_offload_nap, &job, sizeof(job), NULL)) {
			zend_clear_exception();
		}
		zta.cancel_once = false;
	}
}

ZEND_FUNCTION(zend_test_offload_abandoned)
{
	ZEND_PARSE_PARAMETERS_NONE();

	RETURN_LONG(atomic_load_explicit(&zta_offload_abandon_count, memory_order_relaxed));
}

/* a lock that is never granted: another open file description of the same file holds it */
ZEND_FUNCTION(zend_test_offload_flock_blocked)
{
	ZEND_PARSE_PARAMETERS_NONE();

	char path[] = "/tmp/php-zend-test-flock-XXXXXX";
	int holder = mkstemp(path);

	if (holder < 0) {
		zend_throw_error(NULL, "Cannot create the lock file");
		RETURN_THROWS();
	}
	int waiter = open(path, O_RDWR);
	unlink(path);
	if (waiter < 0 || flock(holder, LOCK_EX) != 0) {
		zend_throw_error(NULL, "Cannot lock the lock file");
	} else if (php_flock_yielding(waiter, LOCK_EX) == 0) {
		zend_throw_error(NULL, "The lock was granted");
	} else {
		/* what a caller that is cancelled sees: -1, ECANCELED, an exception */
		ZEND_ASSERT(errno == ECANCELED && EG(exception));
	}
	close(holder);
	if (waiter >= 0) {
		close(waiter);
	}
}

typedef struct {
	int fd;
	long ms;
} zta_unlock_arg;

static void *zta_unlock_later(void *p)
{
	zta_unlock_arg *a = p;

	zta_sleep_ms(a->ms);
	flock(a->fd, LOCK_UN);
	free(a);
	return NULL;
}

ZEND_FUNCTION(zend_test_offload_flock_wait)
{
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	char path[] = "/tmp/php-zend-test-flock-XXXXXX";
	int holder = mkstemp(path);

	if (holder < 0) {
		zend_throw_error(NULL, "Cannot create the lock file");
		RETURN_THROWS();
	}
	int waiter = open(path, O_RDWR);
	unlink(path);
	if (waiter < 0 || flock(holder, LOCK_EX) != 0) {
		zend_throw_error(NULL, "Cannot lock the lock file");
		close(holder);
		if (waiter >= 0) {
			close(waiter);
		}
		RETURN_THROWS();
	}

	zta_unlock_arg *arg = malloc(sizeof(*arg));
	pthread_t thread;
	arg->fd = holder;
	arg->ms = (long) ms;
	pthread_create(&thread, NULL, zta_unlock_later, arg);

	zend_hrtime_t start = zend_hrtime();
	int rc = php_flock_yielding(waiter, LOCK_EX);
	zend_hrtime_t took_ms = (zend_hrtime() - start) / 1000000;

	pthread_join(thread, NULL);
	close(holder);
	close(waiter);
	if (rc != 0) {
		RETURN_THROWS();
	}
	RETURN_BOOL(took_ms + 5 >= (zend_hrtime_t) ms);
}

ZEND_FUNCTION(zend_test_offload_waitpid)
{
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	pid_t pid = fork();

	if (pid == 0) {
		zta_sleep_ms((long) ms);
		_exit(5);
	}
	if (pid < 0) {
		zend_throw_error(NULL, "fork() failed");
		RETURN_THROWS();
	}
	int status = 0;
	pid_t rc = php_waitpid_yielding(pid, &status, 0);
	if (rc != pid) {
		/* cancelled: the child is not ours to leave behind */
		kill(pid, SIGKILL);
		waitpid(pid, NULL, 0);
		RETURN_THROWS();
	}
	RETURN_LONG(WIFEXITED(status) ? WEXITSTATUS(status) : -1);
}

void zend_test_io_additions_init(int module_number)
{
	zend_register_functions(NULL, ext_functions, NULL, MODULE_PERSISTENT);
}
