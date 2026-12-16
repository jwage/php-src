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
#include "php_io_hooks.h"
#include "php_io_hooks_ext.h"
#include "php_offload.h"
#include "php_network.h"
#include "main/flock_compat.h"

#ifdef PHP_WIN32

PHPAPI bool php_offload_run(php_offload_fn fn, void *arg)
{
	fn(arg);
	return true;
}

PHPAPI bool php_offload_run_copy(php_offload_fn fn, void *arg, size_t size ZEND_ATTRIBUTE_UNUSED, php_offload_fn abandon ZEND_ATTRIBUTE_UNUSED)
{
	fn(arg);
	return true;
}

PHPAPI void php_offload_set_max_threads(unsigned int max ZEND_ATTRIBUTE_UNUSED)
{
}

PHPAPI int php_flock_yielding(int fd, int operation)
{
	return flock(fd, operation);
}

#else

#include <pthread.h>
#include <sys/wait.h>
#include <signal.h>
#include <unistd.h>
#include <poll.h>
#include <fcntl.h>

#define PHP_OFFLOAD_STACK_SIZE (512 * 1024)
#define PHP_OFFLOAD_PIPE_CACHE 16

/* The copy of the argument of php_offload_run_copy() follows the job in the same
 * allocation: aligning the job like malloc() does keeps the copy aligned for any type. */
typedef struct _php_offload_job {
	alignas(max_align_t) php_offload_fn fn;
	void *arg;
	int notify_fd;
	struct _php_offload_job *next;
	/* the fields below are guarded by offload_mutex */
	bool started;
	bool done;
	bool abandoned;
	/* a job that owns a private copy of its argument (php_offload_run_copy()) */
	bool owned;
	int pipe_fds[2];
	php_offload_fn abandon_fn;
} php_offload_job;

static pthread_mutex_t offload_mutex = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t offload_cond = PTHREAD_COND_INITIALIZER;
static php_offload_job *offload_head = NULL, *offload_tail = NULL;
static unsigned int offload_threads = 0;
static unsigned int offload_idle = 0;
static unsigned int offload_pending = 0; /* queued, not yet taken by a thread */
static unsigned int offload_max = 4;
static pthread_once_t offload_atfork_once = PTHREAD_ONCE_INIT;

/* Every thread that runs requests (ZTS) shares this cache, so it has a lock. */
static pthread_mutex_t offload_pipe_mutex = PTHREAD_MUTEX_INITIALIZER;
static int offload_pipes[PHP_OFFLOAD_PIPE_CACHE][2];
static unsigned int offload_pipe_count = 0;

PHPAPI void php_offload_set_max_threads(unsigned int max)
{
	pthread_mutex_lock(&offload_mutex);
	ZEND_ASSERT((offload_threads == 0 || offload_max == max)
		&& "the offload pool is process wide: set its size before PHP threads start");
	offload_max = max;
	pthread_mutex_unlock(&offload_mutex);
}

static void *php_offload_thread(void *unused)
{
	pthread_mutex_lock(&offload_mutex);
	for (;;) {
		while (!offload_head) {
			offload_idle++;
			pthread_cond_wait(&offload_cond, &offload_mutex);
			offload_idle--;
		}

		php_offload_job *job = offload_head;
		offload_head = job->next;
		if (!offload_head) {
			offload_tail = NULL;
		}
		offload_pending--;
		job->started = true;
		pthread_mutex_unlock(&offload_mutex);

		int fd = job->notify_fd;
		job->fn(job->arg);

		if (!job->owned) {
			/* the caller may reuse or free the job as soon as it is told */
			char done = 1;
			while (write(fd, &done, 1) < 0 && errno == EINTR) {}
			pthread_mutex_lock(&offload_mutex);
			continue;
		}

		pthread_mutex_lock(&offload_mutex);
		if (job->abandoned) {
			/* the request that wanted the result is gone: the job is ours */
			pthread_mutex_unlock(&offload_mutex);
			if (job->abandon_fn) {
				job->abandon_fn(job->arg);
			}
			close(job->pipe_fds[0]);
			close(job->pipe_fds[1]);
			free(job);
			pthread_mutex_lock(&offload_mutex);
			continue;
		}
		job->done = true;
		pthread_mutex_unlock(&offload_mutex);
		/* the caller may free the job as soon as it is told */
		char done = 1;
		while (write(fd, &done, 1) < 0 && errno == EINTR) {}
		pthread_mutex_lock(&offload_mutex);
	}
	return NULL;
}

/* A fork() while another thread holds one of the locks would leave it locked in
 * the child for good, so the parent takes them all around the fork. */
static void php_offload_before_fork(void)
{
	pthread_mutex_lock(&offload_mutex);
	pthread_mutex_lock(&offload_pipe_mutex);
}

static void php_offload_after_fork_parent(void)
{
	pthread_mutex_unlock(&offload_pipe_mutex);
	pthread_mutex_unlock(&offload_mutex);
}

/* After fork() only the calling thread exists in the child. */
static void php_offload_after_fork_child(void)
{
	/* the cached notification pipes are shared with the parent: the child must not
	 * take one and read the bytes meant for the parent's request */
	for (unsigned int i = 0; i < offload_pipe_count; i++) {
		close(offload_pipes[i][0]);
		close(offload_pipes[i][1]);
	}
	offload_pipe_count = 0;
	pthread_mutex_unlock(&offload_pipe_mutex);

	/* the helper threads are gone, and so are the jobs they or the parent's request
	 * were working on */
	pthread_cond_init(&offload_cond, NULL);
	offload_head = offload_tail = NULL;
	offload_threads = 0;
	offload_idle = 0;
	offload_pending = 0;
	pthread_mutex_unlock(&offload_mutex);
}

static void php_offload_register_atfork(void)
{
	pthread_atfork(php_offload_before_fork, php_offload_after_fork_parent, php_offload_after_fork_child);
}

/* Called with offload_mutex held. */
static bool php_offload_start_thread(void)
{
	pthread_attr_t attr;
	pthread_t thread;
	sigset_t all, old;
	int rc;

	pthread_attr_init(&attr);
	pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
	pthread_attr_setstacksize(&attr, PHP_OFFLOAD_STACK_SIZE);
	/* signals are for the thread that runs requests */
	sigfillset(&all);
	pthread_sigmask(SIG_SETMASK, &all, &old);
	rc = pthread_create(&thread, &attr, php_offload_thread, NULL);
	pthread_sigmask(SIG_SETMASK, &old, NULL);
	pthread_attr_destroy(&attr);

	if (rc != 0) {
		return false;
	}
	offload_threads++;
	return true;
}

static bool php_offload_pipe_get(int fds[2])
{
	pthread_mutex_lock(&offload_pipe_mutex);
	if (offload_pipe_count > 0) {
		offload_pipe_count--;
		fds[0] = offload_pipes[offload_pipe_count][0];
		fds[1] = offload_pipes[offload_pipe_count][1];
		pthread_mutex_unlock(&offload_pipe_mutex);
		return true;
	}
	pthread_mutex_unlock(&offload_pipe_mutex);
	/* from the first pipe on, a fork must not leave the child with the parent's */
	pthread_once(&offload_atfork_once, php_offload_register_atfork);
	if (pipe(fds) != 0) {
		return false;
	}
	for (int i = 0; i < 2; i++) {
		fcntl(fds[i], F_SETFD, FD_CLOEXEC);
	}
	fcntl(fds[0], F_SETFL, fcntl(fds[0], F_GETFL) | O_NONBLOCK);
	return true;
}

static void php_offload_pipe_put(int fds[2])
{
	pthread_mutex_lock(&offload_pipe_mutex);
	if (offload_pipe_count < PHP_OFFLOAD_PIPE_CACHE) {
		offload_pipes[offload_pipe_count][0] = fds[0];
		offload_pipes[offload_pipe_count][1] = fds[1];
		offload_pipe_count++;
		pthread_mutex_unlock(&offload_pipe_mutex);
		return;
	}
	pthread_mutex_unlock(&offload_pipe_mutex);
	close(fds[0]);
	close(fds[1]);
}

/* Takes the thread's notification, if it has come. Returns 1 when it has, 0 when
 * not yet, and -1 when the pipe is broken: it is ours and nothing else touches it,
 * so that does not happen, but a caller that kept trying would spin at full speed. */
static int php_offload_take_notification(int rfd)
{
	char buf;
	ssize_t n = read(rfd, &buf, 1);

	if (n == 1) {
		return 1;
	}
	if (n < 0 && errno != EAGAIN && errno != EINTR) {
		return -1;
	}
	return 0;
}

/* Waits for the thread's notification of a job that is running, without the provider. */
static void php_offload_drain(int rfd)
{
	struct pollfd p = {.fd = rfd, .events = POLLIN};

	for (;;) {
		int n = poll(&p, 1, -1);
		if (n > 0) {
			if (php_offload_take_notification(rfd) != 0) {
				return;
			}
		} else if (n < 0 && errno != EINTR) {
			return;
		}
	}
}

/* Removes a job that no thread has taken yet. offload_mutex is held. */
static void php_offload_unqueue(php_offload_job *job)
{
	php_offload_job **link = &offload_head, *prev = NULL;

	while (*link && *link != job) {
		prev = *link;
		link = &prev->next;
	}
	if (*link) {
		*link = job->next;
		if (offload_tail == job) {
			offload_tail = prev;
		}
		offload_pending--;
	}
}

/* Queues the job and makes sure a thread will take it. Returns false, with the
 * job not queued, when no thread exists to run it. */
static bool php_offload_submit(php_offload_job *job)
{
	pthread_mutex_lock(&offload_mutex);
	job->next = NULL;
	if (offload_tail) {
		offload_tail->next = job;
	} else {
		offload_head = job;
	}
	offload_tail = job;
	offload_pending++;
	/* a thread that was signalled but has not woken yet still counts as idle:
	 * start another one whenever the jobs outnumber the idle threads */
	if (offload_pending <= offload_idle) {
		pthread_cond_signal(&offload_cond);
	} else if (offload_threads >= offload_max || !php_offload_start_thread()) {
		if (offload_threads == 0) {
			php_offload_unqueue(job);
			pthread_mutex_unlock(&offload_mutex);
			return false;
		}
		/* all threads are busy: one picks the job up when it is done */
	}
	pthread_mutex_unlock(&offload_mutex);
	return true;
}

/* Waits for the job's notification. Returns true when the job has finished. Returns
 * false when the wait was cancelled (the request is going away: the provider failed the
 * wait with an exception pending, see php_io_poll() in php_io_hooks.h): a job that has
 * not started is withdrawn, and a running one is waited for only when its arguments
 * live on the caller's stack. An owned job is handed over to the thread, which
 * cleans it up, so nothing waits on a helper thread. The abandon callback of an owned
 * job runs exactly once, in one of three places: on the calling thread when the job
 * was withdrawn before a thread took it (fn never ran) or when it had finished and
 * its result was never collected, and on the helper thread when fn was still running
 * (right after it returns). A provider that answers early is a wakeup, and the wait goes on;
 * one that fails without an exception is broken, and the job is waited for without it. */
static bool php_offload_wait(php_offload_job *job, int *fds)
{
	bool finished = false;
	php_deadline forever;

	php_deadline_init_infinite(&forever);
	while (!finished) {
		int events = php_io_poll(NULL, fds[0], PHP_POLL_READ, &forever);
		if (events > 0) {
			finished = php_offload_take_notification(fds[0]) != 0;
		} else if (php_io_failed_by_exception(events)) {
			break;
		} else if (events < 0 && errno != EINTR) {
			/* the provider failed without an exception, and would again: the job runs on the
			 * caller's stack or owns the pipe, so it has to be waited for, without the provider */
			php_offload_drain(fds[0]);
			finished = true;
		}
		/* 0: the provider woke early, wait again */
	}
	if (finished) {
		return true;
	}

	pthread_mutex_lock(&offload_mutex);
	if (!job->started) {
		/* no thread has seen the job and none can any more: fn never ran */
		php_offload_unqueue(job);
		pthread_mutex_unlock(&offload_mutex);
		php_offload_pipe_put(fds);
		if (job->owned) {
			/* on this thread, nothing else touches the copy */
			if (job->abandon_fn) {
				job->abandon_fn(job->arg);
			}
			free(job);
		}
	} else if (job->owned && !job->done) {
		job->abandoned = true;
		pthread_mutex_unlock(&offload_mutex);
		/* the thread calls abandon_fn, closes the pipe and frees the job */
	} else {
		pthread_mutex_unlock(&offload_mutex);
		/* the thread is done with the job once it has written its notification */
		php_offload_drain(fds[0]);
		php_offload_pipe_put(fds);
		if (job->owned) {
			/* fn has finished but nobody took the result: on this thread,
			 * with nothing running concurrently */
			if (job->abandon_fn) {
				job->abandon_fn(job->arg);
			}
			free(job);
		}
	}
	return false;
}

PHPAPI bool php_offload_run(php_offload_fn fn, void *arg)
{
	php_offload_job job = {.fn = fn, .arg = arg};
	int fds[2];

	if (!php_io_can_yield() || !php_offload_pipe_get(fds)) {
		fn(arg);
		return true;
	}
	job.notify_fd = fds[1];

	if (!php_offload_submit(&job)) {
		/* no thread could be started: run it here */
		php_offload_pipe_put(fds);
		fn(arg);
		return true;
	}

	if (!php_offload_wait(&job, fds)) {
		return false;
	}
	php_offload_pipe_put(fds);
	return true;
}

PHPAPI bool php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon)
{
	int fds[2];

	if (!php_io_can_yield() || !php_offload_pipe_get(fds)) {
		fn(arg);
		return true;
	}

	/* libc malloc(), not emalloc(): the job is freed on a helper thread, which has
	 * no Zend memory manager, when the request that made it is gone */
	php_offload_job *job = size > SIZE_MAX - sizeof(php_offload_job) ? NULL : malloc(sizeof(php_offload_job) + size);
	if (!job) {
		php_offload_pipe_put(fds);
		fn(arg);
		return true;
	}
	memset(job, 0, sizeof(php_offload_job));
	memcpy(job + 1, arg, size);
	job->fn = fn;
	job->arg = job + 1;
	job->owned = true;
	job->abandon_fn = abandon;
	job->notify_fd = fds[1];
	job->pipe_fds[0] = fds[0];
	job->pipe_fds[1] = fds[1];

	if (!php_offload_submit(job)) {
		free(job);
		php_offload_pipe_put(fds);
		fn(arg);
		return true;
	}

	if (!php_offload_wait(job, fds)) {
		return false;
	}
	memcpy(arg, job->arg, size);
	free(job);
	php_offload_pipe_put(fds);
	return true;
}

/* Waiting for a lock or a child polls with a growing pause instead of blocking a
 * helper thread: the wait can last as long as another request holds the lock,
 * and that request may itself need a helper thread to finish. The pause is a TIMER
 * operation of the provider. False when it was cancelled: errno is ECANCELED and the
 * exception that reports it is pending. */
static bool php_offload_pause(unsigned int *ms)
{
	if (php_io_sleep(php_io_deadline_from_ms(*ms), NULL) == FAILURE) {
		errno = ECANCELED;
		return false;
	}
	if (*ms < 50) {
		*ms += *ms < 10 ? 2 : 10;
	}
	return true;
}

PHPAPI int php_flock_yielding(int fd, int operation)
{
	if (!php_io_can_yield() || (operation & LOCK_NB) || (operation & ~LOCK_NB) == LOCK_UN) {
		return flock(fd, operation);
	}

	unsigned int ms = 1;
	for (;;) {
		if (flock(fd, operation | LOCK_NB) == 0) {
			return 0;
		}
		if (!PHP_IS_TRANSIENT_ERROR(errno)) {
			return -1;
		}
		if (!php_offload_pause(&ms)) {
			/* errno is ECANCELED, an exception is pending */
			return -1;
		}
	}
}

PHPAPI pid_t php_waitpid_yielding(pid_t pid, int *status, int options)
{
	if (!php_io_can_yield() || (options & WNOHANG)) {
		return waitpid(pid, status, options);
	}

	unsigned int ms = 1;
	for (;;) {
		pid_t ret = waitpid(pid, status, options | WNOHANG);
		if (ret != 0) {
			if (ret == -1 && errno == EINTR) {
				continue;
			}
			return ret;
		}
		if (!php_offload_pause(&ms)) {
			return -1;
		}
	}
}

#endif
