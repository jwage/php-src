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

#include "php.h"
#include "php_network.h"
#include "php_offload.h"
#include "main/flock_compat.h"

#ifdef PHP_WIN32

PHPAPI void php_offload_run(php_offload_fn fn, void *arg)
{
	fn(arg);
}

PHPAPI void php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon)
{
	fn(arg);
}

PHPAPI void php_offload_set_max_threads(unsigned int max)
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

typedef struct _php_offload_job {
	php_offload_fn fn;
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

/* After fork() only the calling thread exists in the child. */
static void php_offload_after_fork_child(void)
{
	pthread_mutex_init(&offload_mutex, NULL);
	pthread_mutex_init(&offload_pipe_mutex, NULL);
	pthread_cond_init(&offload_cond, NULL);
	offload_head = offload_tail = NULL;
	offload_threads = 0;
	offload_idle = 0;
	offload_pending = 0;
	/* the cached notification pipes are shared with the parent: the child must not
	 * take one and read the bytes meant for the parent's request */
	for (unsigned int i = 0; i < offload_pipe_count; i++) {
		close(offload_pipes[i][0]);
		close(offload_pipes[i][1]);
	}
	offload_pipe_count = 0;
}

static void php_offload_register_atfork(void)
{
	pthread_atfork(NULL, NULL, php_offload_after_fork_child);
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

/* Waits for the thread's notification of a job that is running. */
static void php_offload_drain(int rfd)
{
	struct pollfd p = {.fd = rfd, .events = POLLIN};
	char buf;

	for (;;) {
		int n = poll(&p, 1, -1);
		if (n > 0 && read(rfd, &buf, 1) == 1) {
			return;
		}
		if (n < 0 && errno != EINTR) {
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

/* Waits for the job's notification. On a bailout (the request is going away)
 * a job that has not started is withdrawn, and a running one is waited for only
 * when its arguments live on the caller's stack. An owned job is handed over to
 * the thread, which cleans it up, so nothing waits on a helper thread. */
static void php_offload_wait(php_offload_job *job, int *fds)
{
	bool finished = false;

	zend_try {
		while (!finished) {
			int events = php_io_wait(fds[0], PHP_POLLREADABLE, -1);
			if (events > 0) {
				char buf;
				ssize_t n = read(fds[0], &buf, 1);
				finished = n == 1;
			}
		}
	} zend_catch {
		pthread_mutex_lock(&offload_mutex);
		if (!job->started) {
			php_offload_unqueue(job);
			pthread_mutex_unlock(&offload_mutex);
			php_offload_pipe_put(fds);
			if (job->owned) {
				free(job);
			}
		} else if (job->owned && !job->done) {
			job->abandoned = true;
			pthread_mutex_unlock(&offload_mutex);
			/* the thread closes the pipe and frees the job */
		} else {
			pthread_mutex_unlock(&offload_mutex);
			php_offload_drain(fds[0]);
			php_offload_pipe_put(fds);
			if (job->owned) {
				free(job);
			}
		}
		zend_bailout();
	} zend_end_try();
}

PHPAPI void php_offload_run(php_offload_fn fn, void *arg)
{
	php_offload_job job = {.fn = fn, .arg = arg};
	int fds[2];

	if (!php_io_wait_can_yield() || !php_offload_pipe_get(fds)) {
		fn(arg);
		return;
	}
	job.notify_fd = fds[1];

	if (!php_offload_submit(&job)) {
		/* no thread could be started: run it here */
		php_offload_pipe_put(fds);
		fn(arg);
		return;
	}

	php_offload_wait(&job, fds);
	php_offload_pipe_put(fds);
}

PHPAPI void php_offload_run_copy(php_offload_fn fn, void *arg, size_t size, php_offload_fn abandon)
{
	int fds[2];

	if (!php_io_wait_can_yield() || !php_offload_pipe_get(fds)) {
		fn(arg);
		return;
	}

	php_offload_job *job = malloc(sizeof(php_offload_job) + size);
	if (!job) {
		php_offload_pipe_put(fds);
		fn(arg);
		return;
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
		return;
	}

	php_offload_wait(job, fds);
	memcpy(arg, job->arg, size);
	free(job);
	php_offload_pipe_put(fds);
}

/* Waiting for a lock or a child polls with a growing pause instead of blocking a
 * helper thread: the wait can last as long as another request holds the lock,
 * and that request may itself need a helper thread to finish. */
static void php_offload_pause(unsigned int *ms)
{
	php_io_wait_handler(NULL, 0, (int) *ms);
	if (*ms < 50) {
		*ms += *ms < 10 ? 2 : 10;
	}
}

PHPAPI int php_flock_yielding(int fd, int operation)
{
	if (!php_io_wait_can_yield() || (operation & LOCK_NB) || (operation & ~LOCK_NB) == LOCK_UN) {
		return flock(fd, operation);
	}

	unsigned int ms = 1;
	for (;;) {
		if (flock(fd, operation | LOCK_NB) == 0) {
			return 0;
		}
		if (!php_errno_is_would_block(errno)) {
			return -1;
		}
		php_offload_pause(&ms);
	}
}

PHPAPI pid_t php_waitpid_yielding(pid_t pid, int *status, int options)
{
	if (!php_io_wait_can_yield() || (options & WNOHANG)) {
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
		php_offload_pause(&ms);
	}
}

#endif
