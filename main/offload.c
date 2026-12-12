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

PHPAPI void php_offload_set_max_threads(unsigned int max)
{
}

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
} php_offload_job;

static pthread_mutex_t offload_mutex = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t offload_cond = PTHREAD_COND_INITIALIZER;
static php_offload_job *offload_head = NULL, *offload_tail = NULL;
static unsigned int offload_threads = 0;
static unsigned int offload_idle = 0;
static unsigned int offload_max = 4;

/* Every thread that runs requests (ZTS) shares this cache, so it has a lock. */
static pthread_mutex_t offload_pipe_mutex = PTHREAD_MUTEX_INITIALIZER;
static int offload_pipes[PHP_OFFLOAD_PIPE_CACHE][2];
static unsigned int offload_pipe_count = 0;

PHPAPI void php_offload_set_max_threads(unsigned int max)
{
	offload_max = max;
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
		pthread_mutex_unlock(&offload_mutex);

		int fd = job->notify_fd;
		job->fn(job->arg);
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

{

	}
}

PHPAPI void php_offload_run(php_offload_fn fn, void *arg)
{
	int fds[2];

		fn(arg);
		return;
	}
	job.notify_fd = fds[1];

		php_offload_pipe_put(fds);

	php_offload_pipe_put(fds);
}

{

}

{
		return flock(fd, operation);
	}

	}
}

{
		return waitpid(pid, status, options);
	}

	}
}

#endif
