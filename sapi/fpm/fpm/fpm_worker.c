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

/*
 * Worker mode.
 *
 * A pool with "worker.script" set runs that script once per child process. The
 * script boots the application and then calls php_worker_handle_request() in a loop,
 * so the booted state stays in memory. A child serves one request at a time, unless
 * "worker.concurrency" says otherwise (see below).
 *
 * The whole life of the worker script is one PHP request as far as the engine
 * is concerned. php_worker_handle_request() resets the per request part of the state
 * around every FastCGI request.
 *
 * Between requests the SAPI and the output layer are kept activated but
 * "unbound": header() and echo are harmless and nothing reaches a client.
 *
 * With "worker.concurrency" above 1 a child serves several requests at once.
 * The scheduler for that is SAPI-neutral and lives in main/php_scheduler.c; what
 * stays here is what is FPM's: the accept loop, a slot's FastCGI connection, the
 * scoreboard and the access log (the fpm_async_* callbacks, below).
 */

#include "fpm_config.h"

#include "php.h"
#include "php_main.h"
#include "php_variables.h"
#include "php_ini.h"
#include "SAPI.h"
#include "zend_exceptions.h"
#include "zend_smart_str.h"
#include "ext/standard/basic_functions.h"
#include "php_output.h"
#include "php_network.h"
#ifdef HAVE_PHP_SESSION
# include "ext/session/php_session.h"
#endif
#include "php_scheduler.h"
#include <fcntl.h>
#include <pthread.h>
#include <signal.h>
#include <time.h>
#include <errno.h>
#ifdef ZTS
# include <sys/resource.h>
# include "zend_signal.h"
#endif

#include "fastcgi.h"

#include "fpm.h"
#include "fpm_php.h"
#include "fpm_request.h"
#include "fpm_log.h"
#include "fpm_status.h"
#include "fpm_stdio.h"
#include "fpm_worker.h"
#include "zlog.h"

ZEND_EXT_TLS bool fpm_worker_idle = false;

/* Every variable of this file that belongs to a request or to the worker script is
 * ZEND_TLS: with worker.threads each PHP thread runs its own worker script, its own
 * scheduler and its own requests. The process wide state is fpm_threads, below. */
ZEND_TLS struct {
	/* the FastCGI request the running code belongs to: with worker.concurrency above 1 it is
	 * that of the slot of the request that runs */
	fcgi_request *request;
	/* the request of the child itself, the one the worker script waits on between requests and
	 * when it never asks for one; fpm_worker.request returns to it when no slot's runs */
	fcgi_request *primary;
	php_worker_counter counter;
	/* the child has to exit */
	bool stop;
	/* the worker script has to be restarted */
	bool restart;
	/* it is restarted to let opcache restart */
	bool opcache_restart;
	bool pending_at_boot;
	int requests_at_boot;
	/* the running script called php_worker_handle_request() */
	bool ready;
	bool in_request;
	/* other requests are suspended, so leave module state alone */
	bool others_in_flight;
	/* the state of a request that has not done anything is recorded, see php_request_state_reset() */
	bool baseline;
	/* requests of this thread the scoreboard knows as running, see fpm_request_thread_busy() */
	int busy;
} fpm_worker;

#ifdef ZTS
/*
 * worker.threads: what the PHP threads of one child share. Each thread runs
 * fpm_worker_run() with its own fcgi_request, its own copy of the worker script
 * and its own scheduler; they only meet here. Written before the threads
 * start, except the atomic counter and what the lock guards.
 */
static struct {
	bool active;
	int threads;
	int max_requests;
	/* requests counted against pm.max_requests, by all threads */
	atomic_int requests;
	int listen_fd;
	const char *script;
	pthread_mutex_t lock;
	pthread_cond_t ended;
	/* threads that have not ended yet; guarded by lock */
	int running;
} fpm_threads;

# define FPM_THREADS_ACTIVE() (fpm_threads.active)
/* for the log: which thread this is, 1 to worker.threads */
ZEND_TLS int fpm_worker_thread_number = 0;
# define fpm_worker_thread_number_or_zero() fpm_worker_thread_number
#else
# define FPM_THREADS_ACTIVE() 0
# define fpm_worker_thread_number_or_zero() 0
#endif

/* The child has to exit. With threads that is every thread: the same flag that a
 * graceful stop sets makes each of them stop accepting, finish what it is running
 * and end. */
static void fpm_worker_stop(void)
{
	fpm_worker.stop = true;
	if (FPM_THREADS_ACTIVE()) {
		fcgi_terminate();
	}
}

/* what the scoreboard record of the child shows follows the threads' requests */
static void fpm_worker_busy_begin(void)
{
	fpm_worker.busy++;
	fpm_request_thread_busy(1);
}

static void fpm_worker_busy_end(void)
{
	if (fpm_worker.busy > 0) {
		fpm_worker.busy--;
		fpm_request_thread_busy(-1);
	}
}

/* pm.max_requests is for the child: with threads one counter serves them all */
static bool fpm_worker_requests_exhausted(void)
{
#ifdef ZTS
	if (FPM_THREADS_ACTIVE()) {
		return fpm_threads.max_requests && atomic_load(&fpm_threads.requests) >= fpm_threads.max_requests;
	}
#endif
	return php_worker_counter_exhausted(&fpm_worker.counter);
}

/* Enters the state between two requests. */
static void fpm_worker_enter_idle(void)
{
	void *server_context = SG(server_context);

	fpm_worker_idle = true;

	php_output_activate();

	/* No client: keep sapi_activate() from reading a body or cookies. */
	SG(server_context) = NULL;
	SG(request_info).request_method = NULL;
	SG(request_info).query_string = NULL;
	SG(request_info).request_uri = NULL;
	SG(request_info).content_type = NULL;
	SG(request_info).content_length = 0;
	SG(request_info).cookie_data = NULL;
	/* a suspended request keeps its script, which is not looked up for nobody */
	SG(request_info).path_translated = NULL;
	/* what a request that is set aside owns is in its slot: sapi_deactivate() of
	 * the next one would free it, and the request again when it is back */
	SG(request_info).content_type_dup = NULL;
	SG(request_info).auth_user = NULL;
	SG(request_info).auth_password = NULL;
	SG(request_info).auth_digest = NULL;
	sapi_activate();
	SG(request_info).no_headers = 1;
	SG(server_context) = server_context;
}

/* Leaves it, dropping whatever was produced while unbound. */
static void fpm_worker_leave_idle(void)
{
	zend_try {
		php_output_end_all();
	} zend_end_try();
	php_output_deactivate();

	/* sapi_started is not set while unbound, so this does not touch the socket */
	SG(sapi_started) = 0;
	SG(request_info).no_headers = 1;
	sapi_deactivate();

	fpm_worker_idle = false;
}

/* The time the input of a request may take to arrive, as php_request_startup() arms it in the
 * other modes: max_input_time, or max_execution_time when that is -1. 0 for no limit. */
static int fpm_worker_input_seconds(void)
{
	zend_long seconds = PG(max_input_time) == -1 ? zend_ini_long_literal("max_execution_time") : PG(max_input_time);

	return seconds > 0 ? (int) MIN(seconds, INT_MAX) : 0;
}

/* Resets request scoped state, then reads the request into it. */
static void fpm_worker_bind(void)
{
	EG(exit_status) = 0;
	SG(sapi_headers).http_response_code = 200;

	fpm_main_init_request_info(fpm_worker.request);
	/* the script the web server asked for is not executed, so it may not exist */
	SG(sapi_headers).http_response_code = 200;

	fpm_request_info();

	zend_try {
		php_output_activate();

		PG(header_is_being_sent) = 0;
		PG(connection_status) = PHP_CONNECTION_NORMAL;

		/* this also applies the configuration of the request's host and directory */
		php_worker_request_begin();
		/* the body is read here: the time of the request's own configuration, counted from
		 * the moment its reading began, bounds all of its input */
		fcgi_request_set_input_limit(fpm_worker.request, fpm_worker_input_seconds());
		sapi_activate();
		fcgi_request_set_input_limit(fpm_worker.request, 0);

		if (PG(max_input_time) == -1) {
			zend_set_timeout(EG(timeout_seconds), 1);
		} else {
			zend_set_timeout(PG(max_input_time), 1);
		}

		if (PG(expose_php)) {
			sapi_add_header(SAPI_PHP_VERSION_HEADER, sizeof(SAPI_PHP_VERSION_HEADER) - 1, 1);
		}

		if (PG(output_handler)) {
			zval oh;

			ZVAL_STR(&oh, zend_string_dup(PG(output_handler), false));
			php_output_start_user(&oh, 0, PHP_OUTPUT_HANDLER_STDFLAGS);
			zval_ptr_dtor(&oh);
		} else if (PG(output_buffering)) {
			php_output_start_user(NULL, PG(output_buffering) > 1 ? PG(output_buffering) : 0, PHP_OUTPUT_HANDLER_STDFLAGS);
		} else if (PG(implicit_flush)) {
			php_output_set_implicit_flush(1);
		}
	} zend_end_try();

	SG(sapi_started) = 1;

	if (fcgi_request_input_timed_out(fpm_worker.request)) {
		/* as a request whose input takes longer than max_input_time ends in the other modes:
		 * a fatal error, the response is 500 and the script does not run. The connection is
		 * closed after the response: the body was not read to its end. */
		int seconds = PG(max_input_time) == -1 ? (int) zend_ini_long_literal("max_execution_time") : (int) PG(max_input_time);

		zend_error(E_ERROR, "Maximum execution time of %d second%s exceeded", seconds, seconds == 1 ? "" : "s");
	}
}

static void fpm_worker_count_request(void)
{
#ifdef ZTS
	bool counted = fpm_worker.counter.counted;
#endif
	bool exhausted = php_worker_counter_count(&fpm_worker.counter);

#ifdef ZTS
	if (FPM_THREADS_ACTIVE() && !counted) {
		/* the per thread counter has no limit; the child's counter has */
		exhausted = fpm_threads.max_requests
			&& atomic_fetch_add(&fpm_threads.requests, 1) + 1 >= fpm_threads.max_requests;
	}
#endif
	if (exhausted) {
		fpm_worker_stop();
		fcgi_request_set_keep(fpm_worker.request, 0);
	}
}

/* the scoreboard has one record per child: a child that serves several requests
 * at once puts the ending request's own information in it before the access log
 * reads it */
ZEND_TLS const fpm_request_timing *fpm_worker_timing = NULL;

static void fpm_worker_end_request(void)
{
	fpm_worker_count_request();

	/* also after requests FPM answered itself: their superglobals were imported.
	 * FAILURE: a fatal error or a timeout in a shutdown function, an output
	 * handler, a destructor or a reset hook left the script's state partly reset.
	 * The response is still finished below, and the script is restarted
	 * instead of serving another request with it. */
	if (php_worker_request_end(fpm_worker.others_in_flight) == FAILURE) {
		fpm_worker.restart = true;
	} else {
		/* the requests set aside have their own state, the next one starts from here */
		fpm_worker.baseline = fpm_worker.others_in_flight;
	}

	/* a shutdown function or destructor may have run out of memory */
	if (php_worker_ran_out_of_memory()) {
		fpm_worker.restart = true;
		php_worker_clear_out_of_memory();
	}

	zend_try {
		php_output_end_all();
		if (EG(exit_status) == 255) {
			fpm_main_apply_error_header();
		}
	} zend_end_try();

	fpm_main_close_request_body();

	if (fpm_worker_timing) {
		fpm_request_info();
		fpm_request_timing_apply(fpm_worker_timing);
	}
	fpm_request_end();
	fpm_log_write(NULL);

	zend_try {
		php_output_deactivate();
	} zend_end_try();

	/* sapi_deactivate() only forgets the body: the engine would free it with
	 * the other resources, which happens when the worker script ends */
	if (SG(request_info).request_body) {
		zend_list_delete(SG(request_info).request_body->res);
		SG(request_info).request_body = NULL;
	}

	/* sends the response and closes the FastCGI request */
	zend_try {
		sapi_deactivate();
	} zend_end_try();

	if (SG(request_info).path_translated) {
		efree(SG(request_info).path_translated);
		SG(request_info).path_translated = NULL;
	}

	zend_unset_timeout();
	/* a directive that could not be put back (a fatal error in its change
	 * handler) is as bad as a failed end */
	if (php_worker_request_cleanup() == FAILURE) {
		fpm_worker.restart = true;
	}

	fpm_stdio_flush_child();

	fpm_worker.in_request = false;
	fpm_worker_busy_end();
}

/* Opcache can only restart once no process uses its memory, which a worker
 * script does for as long as it runs. A script started while the restart was
 * already pending serves a request before it makes way again. */
static bool fpm_worker_opcache_wants_restart(void)
{
	bool served = fpm_worker.counter.requests > fpm_worker.requests_at_boot;

	if (zend_accel_restart_is_pending()) {
		return !fpm_worker.pending_at_boot || served;
	}

	/* booted during a restart: this script never got to use the cache */
	return served && zend_accel_request_is_uncached();
}

static bool fpm_worker_accept_idle(void)
{
	if (fpm_worker_opcache_wants_restart()) {
		fpm_worker.restart = fpm_worker.opcache_restart = true;
		return false;
	}

	return true;
}

/* Warnings about the request, e.g. a body over post_max_size, must not reach
 * the error handler the application installed while booting. */
static bool fpm_worker_read_request(void)
{
	zval error_handler;
	bool handled = true;

	ZVAL_COPY_VALUE(&error_handler, &EG(user_error_handler));
	ZVAL_UNDEF(&EG(user_error_handler));

	zend_try {
		fpm_worker_bind();
		if (SG(request_info).request_method) {
			php_worker_import_superglobals();
			handled = false;
		}
	} zend_end_try();

	ZVAL_COPY_VALUE(&EG(user_error_handler), &error_handler);

	return !handled;
}

/* Waits for a request the worker script has to handle. Requests FPM answers
 * itself, such as ping and status, are served on the way. */
static bool fpm_worker_accept(bool (*idle)(void))
{
	bool accepted = false;

	fcgi_request_set_idle_hook(fpm_worker.request, idle);

	while (!fpm_worker.stop && !fpm_worker.restart) {
		if (fcgi_accept_request(fpm_worker.request) < 0) {
			if (!fpm_worker.restart) {
				fpm_worker_stop();
			}
			break;
		}

		fpm_worker_leave_idle();
		fpm_worker.in_request = true;
		fpm_worker_busy_begin();
		php_worker_counter_begin(&fpm_worker.counter);
		zend_memory_reset_peak_usage();

		if (fpm_worker_read_request() && !fpm_status_handle_request()) {
			accepted = true;
			break;
		}

		fpm_worker_end_request();
		fpm_worker_enter_idle();
	}

	fcgi_request_set_idle_hook(fpm_worker.request, NULL);

	return accepted;
}

/*
 * Experimental: several requests per child.
 *
 * With "worker.concurrency" above 1 the requests of a child (or of one of its
 * threads) are scheduled by main/php_scheduler.c: each runs on its own fiber, and
 * when PHP is about to wait for a socket or sleeps, another one runs. What is
 * FPM's own is here, and is given to the scheduler as php_scheduler_ops: how a
 * request arrives (the listening socket, FastCGI connections), what a slot holds
 * (a fcgi_request, the scoreboard bookkeeping), how a request ends (the response,
 * the access log) and when the child has to drain.
 *
 * Objects, statics and globals of the application are shared by the requests in
 * flight. A request that started a session does not yield anymore.
 */

/* what FPM keeps for each of the scheduler's slots */
typedef struct {
	fcgi_request *request;
	/* when a connection was accepted whose request was not read yet */
	uint64_t pending_since;
	/* the client left before its request was read */
	bool unread;
	bool counted;
	int request_body_fd;
	fpm_request_timing timing;
} fpm_async_slot;

static fpm_async_slot *fpm_async_data(int index)
{
	return php_scheduler_slot_data(php_scheduler_slot_at(index));
}

static bool fpm_async_never_wait(void)
{
	return false;
}

static void *fpm_async_slot_init(int index)
{
	/* aborts when out of memory, like the allocation of the slots */
	fpm_async_slot *slot = pecalloc(1, sizeof(*slot), 1);

	slot->request = fcgi_init_request(
		fcgi_request_get_listen_fd(fpm_worker.request), NULL, NULL, NULL);
	fcgi_request_set_idle_hook(slot->request, fpm_async_never_wait);
	fcgi_request_defer_read(slot->request, true);

	return slot;
}

static bool fpm_async_is_draining(void)
{
	return fpm_worker.stop || fpm_worker.restart || fcgi_in_shutdown()
		|| fpm_worker_opcache_wants_restart();
}

static void fpm_async_drained(void)
{
	if (fcgi_in_shutdown()) {
		fpm_worker_stop();
	} else if (!fpm_worker.stop) {
		fpm_worker.restart = fpm_worker.opcache_restart = true;
	}
}

static bool fpm_async_has_pending(void)
{
	for (int i = 0; i < php_scheduler_slot_count(); i++) {
		fpm_async_slot *slot = fpm_async_data(i);

		if (!php_scheduler_slot_active(php_scheduler_slot_at(i)) && slot->pending_since
				&& fcgi_request_get_fd(slot->request) >= 0) {
			return true;
		}
	}

	return false;
}

/* what new requests arrive on */
static unsigned int fpm_async_poll_new(struct pollfd *fds, bool draining)
{
	unsigned int count = 0;
	bool listening = false;
	bool free_slot = false;

	for (int i = 0; i < php_scheduler_slot_count(); i++) {
		fpm_async_slot *slot = fpm_async_data(i);
		int fd;

		if (php_scheduler_slot_active(php_scheduler_slot_at(i))) {
			continue;
		}
		free_slot = true;
		fd = fcgi_request_get_fd(slot->request);
		if (draining && !(fd >= 0 && slot->pending_since)) {
			continue;
		}
		if (fd < 0) {
			if (listening) {
				continue;
			}
			listening = true;
			fd = fcgi_request_get_listen_fd(slot->request);
		}
		fds[count++] = (struct pollfd) {.fd = fd, .events = POLLIN};
	}
	if (!draining && !listening && free_slot) {
		/* every free slot keeps an idle connection: a new one takes the place of one of them.
		 * With no free slot the listen socket stays out of the set: it is readable as long as
		 * connections are queued, and nothing would consume it, so poll() would return at once. */
		fds[count++] = (struct pollfd) {.fd = fcgi_request_get_listen_fd(fpm_async_data(0)->request), .events = POLLIN};
	}

	return count;
}

static void fpm_async_poll_failed(void)
{
	fpm_worker_stop();
}

/* How often the request loop tells the master that it runs. The master looks at it once a
 * heartbeat, and only ends a child once the loop did not run for request_terminate_timeout
 * (a second or more), so it need not be exact. */
#define FPM_ASYNC_LOOP_TICK_INTERVAL_MS 100

/* when the master was told last, 0 while it is told nothing */
ZEND_TLS uint64_t fpm_async_last_loop_tick = 0;

/* The request loop does not run for the moment (see its callers) */
static void fpm_async_loop_stopped(void)
{
	if (fpm_async_last_loop_tick) {
		fpm_async_last_loop_tick = 0;
		fpm_request_loop_stop();
	}
}

/* a connection that stays silent does not hold a slot forever */
static void fpm_async_tick(uint64_t now)
{
	/* The loop runs again after every wait of every request. A request that does not give
	 * way keeps it from running, which is what request_terminate_timeout looks for, in the
	 * master: the child cannot end a request that does not let it look. */
	if (fpm_php_worker_terminate_timeout()
			&& (!fpm_async_last_loop_tick || now - fpm_async_last_loop_tick >= FPM_ASYNC_LOOP_TICK_INTERVAL_MS)) {
		fpm_async_last_loop_tick = now ? now : 1;
		fpm_request_loop_tick();
	}

	for (int i = 0; i < php_scheduler_slot_count(); i++) {
		fpm_async_slot *slot = fpm_async_data(i);

		if (!php_scheduler_slot_active(php_scheduler_slot_at(i)) && slot->pending_since && now - slot->pending_since > 5000) {
			fcgi_close(slot->request, 1, 0);
			slot->pending_since = 0;
			/* closing it left the record "finishing" */
			if (php_scheduler_in_flight() == 0) {
				fpm_request_stage_idle();
			}
		}
	}
}

static int fpm_async_terminate_timeout(void)
{
	return fpm_php_worker_terminate_timeout();
}

static php_scheduler_slot *fpm_async_accept(const struct pollfd *ready)
{
	ZEND_TLS int failed_accepts = 0;
	php_scheduler_slot *found = NULL;
	fpm_async_slot *slot = NULL;
	int size = php_scheduler_slot_count();

	for (int i = 0; i < size && !found; i++) {
		php_scheduler_slot *candidate = php_scheduler_slot_at(i);
		fpm_async_slot *candidate_data = php_scheduler_slot_data(candidate);
		int fd = fcgi_request_get_fd(candidate_data->request);

		if (!php_scheduler_slot_active(candidate) && (fd == ready->fd
				|| (fd < 0 && ready->fd == fcgi_request_get_listen_fd(candidate_data->request)))) {
			found = candidate;
			slot = candidate_data;
		}
	}
	if (!found && ready->fd == fcgi_request_get_listen_fd(fpm_async_data(0)->request)) {
		for (int i = 0; i < size && !found; i++) {
			php_scheduler_slot *candidate = php_scheduler_slot_at(i);
			fpm_async_slot *idle = php_scheduler_slot_data(candidate);

			if (!php_scheduler_slot_active(candidate) && !idle->pending_since && fcgi_request_get_fd(idle->request) >= 0) {
				fcgi_close(idle->request, 1, 0);
				found = candidate;
				slot = idle;
			}
		}
	}
	if (!found) {
		return NULL;
	}
	errno = 0;
	int accepted = fcgi_accept_request(slot->request);
	/* lost the race for a connection to another child, or the peer went
	 * away before sending anything: nothing is wrong */
	bool benign = accepted < 0 && (PHP_IS_TRANSIENT_ERROR(errno) || errno == 0);
	if (accepted == -2) {
		/* connected, nothing read yet: it comes back when the socket is readable */
		slot->pending_since = php_scheduler_now_ms();
		return NULL;
	}
	slot->pending_since = 0;
	if (accepted < 0) {
		/* e.g. out of descriptors: the socket stays readable, do not spin on it */
		if (!benign && !fcgi_in_shutdown() && ++failed_accepts >= 100) {
			zlog(ZLOG_ERROR, "child %d, accepting connections keeps failing, stopping", (int) getpid());
			fpm_worker_stop();
		}
		return NULL;
	}
	failed_accepts = 0;

	return found;
}

static void fpm_async_bind(void *data)
{
	fpm_async_slot *slot = data;

	fpm_worker.request = slot->request;
	fpm_worker_leave_idle();
	fpm_worker.in_request = true;
	php_worker_counter_begin(&fpm_worker.counter);
	slot->unread = false;
}

static void fpm_async_bind_failed(void *data)
{
	fpm_async_slot *slot = data;

	/* no stack for another request: this one is told so, the rest go on. It was not read yet, so
	 * PHP has no response to send: answer it here, under its own request id, and close the
	 * connection. It does not count towards pm.max_requests, the client or the proxy retries it. */
	static const char busy[] = "Status: 503 Service Unavailable\r\nContent-Type: text/plain\r\n\r\n"
		"No capacity for another request, try again.\n";

	zlog(ZLOG_WARNING, "child %d, out of memory for another request (fiber stack), answered it with 503", (int) getpid());
	fcgi_answer_unread(slot->request, busy, sizeof(busy) - 1);
	fpm_worker.in_request = false;
	fpm_worker_enter_idle();
}

static void fpm_async_started(void *data)
{
	fpm_worker_busy_begin();
}

/* Reads the request, in the request's own fiber: a client that is slow to send
 * its form data gives way to the others instead of holding them up. Returns
 * false when there is nothing for the script to do. */
static bool fpm_async_read_request(void *data)
{
	fpm_async_slot *slot = data;

	fpm_request_timing_now(&slot->timing);

	/* The boot state is recorded before this request can give way: reading it is the
	 * first place it waits, and a request that is set aside leaves the thread in the
	 * recorded state for the next one. Recorded later, the first request to wait
	 * would leave the thread in a state with nothing recorded (no autoloaders, say)
	 * and the next request would start from it. */
	if (!fpm_worker.baseline) {
		bool started = false;

		/* a fatal error while the modules start (a session handler, say) must
		 * not end the script under the requests that are in flight */
		zend_try {
			php_worker_boot_done();
			started = true;
		} zend_end_try();

		if (!started) {
			zend_unset_timeout();
			SG(sapi_headers).http_response_code = 500;
			fpm_worker.restart = true;
			return false;
		}
		fpm_worker.baseline = true;
	}

	/* the headers are read before the configuration of the request's host and directory is
	 * known: with the value of the pool, as the body is read with the request's own */
	fcgi_request_set_input_limit(slot->request, fpm_worker_input_seconds());
	if (fcgi_read_accepted(slot->request) < 0) {
		slot->unread = true;
		return false;
	}

	if (!fpm_worker_read_request() || fpm_status_handle_request()) {
		return false;
	}

	PG(ignore_user_abort) = 1;
	EG(exit_status) = 0;

	return true;
}

/* In the request's fiber, once the engine is done with the response: the last block and the end
 * of the request are written here, where a client that has not taken what was sent before only
 * makes this request wait. In finish() a write that would block is dropped, and with it the end of
 * the response (the proxy reports a truncated response or a 502). */
static void fpm_async_response_end(void *data)
{
	fpm_async_slot *slot = data;

	zend_try {
		if (EG(exit_status) == 255) {
			fpm_main_apply_error_header();
		}
		/* a response without output has not sent its headers yet */
		if (!SG(headers_sent)) {
			sapi_send_headers();
		}
	} zend_end_try();

	/* the rest of the output buffer and FCGI_END_REQUEST */
	fcgi_end(slot->request);
}

/* The scheduler moves the request's state into its context and leaves the child
 * in the state between two requests (fpm_worker_enter_idle); this is what the
 * registry does not know */
static void fpm_async_suspend(void *data)
{
	fpm_async_slot *slot = data;

	slot->counted = fpm_worker.counter.counted;
	fpm_worker.in_request = false;
	slot->request_body_fd = fpm_main_swap_request_body_fd(-1);
}

static void fpm_async_resume(void *data)
{
	fpm_async_slot *slot = data;

	fpm_worker.counter.counted = slot->counted;
	fpm_main_swap_request_body_fd(slot->request_body_fd);

	fpm_worker.request = slot->request;
	fpm_worker.in_request = true;
}

static void fpm_async_finish(void *data, bool others_in_flight)
{
	fpm_async_slot *slot = data;

	if (slot->unread) {
		/* nothing was bound and nobody is waiting for an answer */
		fpm_worker.in_request = false;
		fpm_worker_busy_end();
		fpm_worker_enter_idle();
		if (!others_in_flight) {
			fpm_request_stage_idle();
		}
		return;
	}

	fpm_worker.others_in_flight = others_in_flight;
	fpm_worker_timing = &slot->timing;
	fpm_worker_end_request();
	fpm_worker_timing = NULL;
	fpm_worker.others_in_flight = false;
	fpm_worker_enter_idle();
	/* the slot's request is not the one a script that fails to boot, or the next boot, uses */
	fpm_worker.request = fpm_worker.primary;
	if (!others_in_flight) {
		fpm_request_stage_idle();
	}
}

/* A request that ran past request_terminate_timeout is unwound in the child and the worker script
 * is restarted: objects are destroyed, and a destructor may wait for something that never ends
 * (ext-parallel's Runtime joins its thread, which runs until its task does). The master does not
 * enforce the limit with worker.concurrency above 1, so a child stuck there would keep its place in
 * the pool, and the connections it accepts, for ever. A watchdog thread gives the unwinding, and the
 * end of the script, as long again as the limit and then ends the child, which the master replaces. */
#ifdef __APPLE__
/* macOS has no pthread_condattr_setclock(): its condition variables always wait on the realtime clock */
# define FPM_WATCHDOG_CLOCK CLOCK_REALTIME
#else
# define FPM_WATCHDOG_CLOCK CLOCK_MONOTONIC
#endif

typedef struct {
	pthread_mutex_t lock;
	pthread_cond_t wake;
	bool disarmed;
	int seconds;
} fpm_async_watchdog;

/* the watchdog of the unwinding that this thread is doing, if any */
ZEND_TLS fpm_async_watchdog *fpm_async_watch = NULL;

static void *fpm_async_watchdog_main(void *arg)
{
	fpm_async_watchdog *watch = arg;
	struct timespec deadline;
	int result = 0;

	clock_gettime(FPM_WATCHDOG_CLOCK, &deadline);
	deadline.tv_sec += watch->seconds;

	pthread_mutex_lock(&watch->lock);
	while (!watch->disarmed && result != ETIMEDOUT) {
		result = pthread_cond_timedwait(&watch->wake, &watch->lock, &deadline);
	}
	bool expired = !watch->disarmed;
	pthread_mutex_unlock(&watch->lock);

	if (expired) {
		zlog(ZLOG_ERROR, "child %d, ending a request that timed out takes more than %d sec, terminating the child",
			(int) getpid(), watch->seconds);
		kill(getpid(), SIGKILL);
	}

	pthread_cond_destroy(&watch->wake);
	pthread_mutex_destroy(&watch->lock);
	free(watch);

	return NULL;
}

static void fpm_async_watchdog_disarm(void);

static void fpm_async_watchdog_arm(int seconds)
{
	pthread_condattr_t attr;
	pthread_t thread;
	fpm_async_watchdog *watch;

	fpm_async_watchdog_disarm();
	watch = calloc(1, sizeof(*watch));

	if (!watch) {
		return;
	}
	watch->seconds = seconds > 0 ? seconds : 1;
	pthread_mutex_init(&watch->lock, NULL);
	pthread_condattr_init(&attr);
#ifndef __APPLE__
	pthread_condattr_setclock(&attr, FPM_WATCHDOG_CLOCK);
#endif
	pthread_cond_init(&watch->wake, &attr);
	pthread_condattr_destroy(&attr);

	if (pthread_create(&thread, NULL, fpm_async_watchdog_main, watch) != 0) {
		zlog(ZLOG_WARNING, "child %d, could not start the watchdog of a terminated request", (int) getpid());
		pthread_cond_destroy(&watch->wake);
		pthread_mutex_destroy(&watch->lock);
		free(watch);
		return;
	}
	pthread_detach(thread);
	fpm_async_watch = watch;
}

static void fpm_async_watchdog_disarm(void)
{
	fpm_async_watchdog *watch = fpm_async_watch;

	if (!watch) {
		return;
	}
	fpm_async_watch = NULL;
	pthread_mutex_lock(&watch->lock);
	watch->disarmed = true;
	pthread_cond_signal(&watch->wake);
	pthread_mutex_unlock(&watch->lock);
}

/* request_terminate_timeout, for one request: the others keep going */
static void fpm_async_expired(void *data, int seconds)
{
	zlog(ZLOG_WARNING, "child %d, request timed out (%d sec), terminating it", (int) getpid(), seconds);
	fpm_async_watchdog_arm(seconds);
}

static void fpm_async_script_unsafe(void)
{
	/* the request has been unwound */
	fpm_async_watchdog_disarm();
	fpm_worker.restart = true;
}

static int fpm_async_blocking_limit_ms(void)
{
	return fpm_php_worker_blocking_warning();
}

/* worker.blocking_warning_ms: a request that computes for a long time holds up the
 * others of its child, which nothing else in the log would show. */
static void fpm_async_blocking_warning(void *data, uint64_t took, int held_up)
{
	zend_string *uri = sapi_getenv(ZEND_STRL("REQUEST_URI"));

	zlog(ZLOG_WARNING, "child %d, a request ran for %llu ms without waiting and held up %d others (worker.blocking_warning_ms): %s",
		(int) getpid(), (unsigned long long) took, held_up, uri ? ZSTR_VAL(uri) : "-");
	if (uri) {
		zend_string_release(uri);
	}
}

static void fpm_async_wait_not_yielding(void *data)
{
	zlog(ZLOG_DEBUG, "child %d, a request waits without letting others run (fiber switching is not possible here, for example in a tick function, a signal handler or a destructor at the end of the request)",
		(int) getpid());
}

static void fpm_async_slot_free(void *data)
{
	fpm_async_slot *slot = data;

	if (fcgi_request_get_fd(slot->request) >= 0) {
		fcgi_close(slot->request, 1, 0);
	}
	fcgi_destroy_request(slot->request);
	pefree(slot, 1);
}

static const php_scheduler_ops fpm_async_ops = {
	.slot_init = fpm_async_slot_init,
	.slot_free = fpm_async_slot_free,
	.is_draining = fpm_async_is_draining,
	.drained = fpm_async_drained,
	.has_pending = fpm_async_has_pending,
	.poll_new = fpm_async_poll_new,
	.poll_failed = fpm_async_poll_failed,
	.tick = fpm_async_tick,
	.terminate_timeout = fpm_async_terminate_timeout,
	.accept = fpm_async_accept,
	.bind = fpm_async_bind,
	.bind_failed = fpm_async_bind_failed,
	.started = fpm_async_started,
	.read_request = fpm_async_read_request,
	.response_end = fpm_async_response_end,
	.suspend = fpm_async_suspend,
	.resume = fpm_async_resume,
	.finish = fpm_async_finish,
	.expired = fpm_async_expired,
	.script_unsafe = fpm_async_script_unsafe,
	.blocking_limit_ms = fpm_async_blocking_limit_ms,
	.blocking_warning = fpm_async_blocking_warning,
	.wait_not_yielding = fpm_async_wait_not_yielding,
};

static bool fpm_async_handle_request(zend_fcall_info_cache *fcc)
{
	if (php_scheduler_init(&fpm_async_ops, fpm_php_worker_concurrency())) {
		/* a child that lost the race for a connection must not block in accept() */
		int listen_fd = fcgi_request_get_listen_fd(fpm_async_data(0)->request);
		fcntl(listen_fd, F_SETFL, fcntl(listen_fd, F_GETFL) | O_NONBLOCK);
	}
	fcgi_set_concurrent(1);

	/* A child that has served nothing is still "creating" in the scoreboard, which the master
	 * does not take for idle: one that lost every race for a connection (pm = ondemand forks
	 * for each one) could never be reaped or trimmed. The record says "accepting" when no
	 * request runs here, and that is what the hook of accept() says for a child without
	 * concurrency. */
	if (php_scheduler_in_flight() == 0) {
		fpm_request_stage_idle();
	}

	bool completed = php_scheduler_handle_request(fcc);

	/* With requests still in flight the script's own code between two calls holds them
	 * up, as a request that does not give way would, and the master keeps looking. With none
	 * the script is only waiting for its turn, which is not a request that is overdue. */
	if (php_scheduler_in_flight() == 0) {
		fpm_async_loop_stopped();
	}

	return completed;
}

/* {{{ Waits for the next request and passes control to the handler */
PHP_FUNCTION(php_worker_handle_request)
{
	zend_fcall_info fci;
	zend_fcall_info_cache fcc;
	zval retval;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_FUNC(fci, fcc)
	ZEND_PARSE_PARAMETERS_END();

	if (!fpm_worker.request) {
		zend_throw_error(NULL, "php_worker_handle_request() can only be called by a worker script, see the \"worker.script\" pool directive");
		RETURN_THROWS();
	}

	if (fpm_worker.in_request) {
		zend_throw_error(NULL, "php_worker_handle_request() cannot be called while a request is being handled");
		RETURN_THROWS();
	}

	if (!fpm_worker.ready) {
		fpm_worker.ready = true;
		php_worker_release_superglobals();
	}

	if (fpm_worker_opcache_wants_restart()) {
		fpm_worker.restart = fpm_worker.opcache_restart = true;
	}

	zend_unset_timeout();

	if (fpm_php_worker_concurrency() > 1) {
		RETURN_BOOL(fpm_async_handle_request(&fcc));
	}

	if (!fpm_worker_accept(fpm_worker_accept_idle)) {
		RETURN_FALSE;
	}

	php_worker_boot_done();

	/* A client going away must not unwind the worker script. */
	PG(ignore_user_abort) = 1;

	if (PG(max_input_time) != -1) {
		zend_set_timeout(zend_ini_long_literal("max_execution_time"), 0);
	}

	fpm_request_executing();
	EG(exit_status) = 0;

	ZVAL_UNDEF(&retval);
	fci.retval = &retval;
	zend_call_function(&fci, &fcc);
	zval_ptr_dtor(&retval);

	if (php_worker_ran_out_of_memory()) {
		zend_bailout();
	}

	zend_object *exception = php_worker_take_exception();

	if (exception) {
		/* An exception nothing handled may have left the application half way
		 * through something. Report it, then let fpm_worker_run() finish the
		 * request and restart the script. */
		zend_exception_error(exception, E_ERROR);
		zend_bailout();
	}

	fpm_worker_end_request();
	fpm_worker_enter_idle();

	RETURN_TRUE;
}
/* }}} */

static bool fpm_worker_start_script_request(void)
{
	SG(server_context) = (void *) fpm_worker.request;
	SG(request_info).request_method = NULL;
	SG(request_info).path_translated = NULL;
	SG(request_info).query_string = NULL;
	SG(request_info).request_uri = NULL;
	SG(request_info).content_type = NULL;
	SG(request_info).content_length = 0;
	fpm_worker_idle = true;

	if (php_request_startup() == FAILURE) {
		return false;
	}

	fpm_worker.pending_at_boot = zend_accel_restart_is_pending();
	fpm_worker.requests_at_boot = fpm_worker.counter.requests;

	/* $_ENV outlives requests, so fill it now, while there are no request
	 * parameters it could capture */
	zend_is_auto_global(ZSTR_KNOWN(ZEND_STR_AUTOGLOBAL_ENV));

	SG(request_info).no_headers = 1;
	/* this is not a response, sapi_deactivate() must not close anything */
	SG(sapi_started) = 0;

	return true;
}

/* Ends the request the engine knows about: the whole run of the worker script. */
static void fpm_worker_end_script_request(void)
{
	/* requests still suspended when the script ended */
	php_scheduler_abort();
	fpm_async_loop_stopped();

	/* a request the script did not get to finish, e.g. after a fatal error */
	bool interrupted = fpm_worker.in_request;

	if (interrupted) {
		fpm_worker_count_request();
		fpm_main_close_request_body();
		if (EG(exit_status) == 255) {
			fpm_main_apply_error_header();
		}
		fpm_request_end();
		fpm_log_write(NULL);
		if (SG(request_info).path_translated) {
			efree(SG(request_info).path_translated);
			SG(request_info).path_translated = NULL;
		}
	}

	/* the engine shutdown restores every directive and resets every module; destroying
	 * the objects of the script can wait for ever (see fpm_async_watchdog) */
	int terminate = fpm_php_worker_terminate_timeout();
	if (terminate > 0) {
		fpm_async_watchdog_arm(terminate);
	}
	php_worker_request_abort();
	php_request_shutdown((void *) 0);
	fpm_async_watchdog_disarm();

	if (interrupted) {
		fpm_stdio_flush_child();
		fpm_worker.in_request = false;
		fpm_worker_busy_end();
	}
	fpm_worker_idle = false;
}

/* The script never asked for a request: answer one with an error instead of
 * restarting the script in a busy loop. */
static void fpm_worker_fail_request(const char *script)
{
	if (!fpm_worker_start_script_request()) {
		fpm_worker_stop();
		return;
	}

	if (fpm_worker_accept(NULL)) {
		zlog(ZLOG_ERROR, "worker script '%s' did not call php_worker_handle_request()", script);
		SG(sapi_headers).http_response_code = 500;
		fpm_worker_end_request();
		fpm_worker_enter_idle();
	}

	fpm_worker_end_script_request();
}

/* A script that ends within this long of its start is a quick death for the pacing below. */
#define FPM_WORKER_QUICK_MS 1000
/* The pause after the second quick death in a row, doubled at every next one, up to the maximum. */
#define FPM_WORKER_PAUSE_FIRST_MS 100
#define FPM_WORKER_PAUSE_MAX_MS 1000
/* php_request_startup() failures in a row after which the child is given up */
#define FPM_WORKER_START_FAILURES_MAX 5

/* How often a pause looks at whether the child has to stop. */
#define FPM_WORKER_PAUSE_STEP_MS 50

/* Waits that long, or until the child has to stop. */
static void fpm_worker_pause(uint64_t ms)
{
#ifdef ZTS
	uint64_t until = php_scheduler_now_ms() + ms;

	while (!fcgi_in_shutdown() && php_scheduler_now_ms() < until) {
		usleep(FPM_WORKER_PAUSE_STEP_MS * 1000);
	}
#else
	(void) ms;
#endif
}

/* With threads, the script of a thread ended and the thread is not stopping: say so, and
 * do not start scripts that fail at once in a loop. A script that lives less than
 * FPM_WORKER_QUICK_MS has a quick death. One that never served a request waits until
 * a second has passed since its start. Whatever it served, the second quick death in
 * a row waits 100 ms, the next ones twice as long as the one before, at most 1 s, so
 * a request that kills the script costs at most one boot a second per thread. A
 * script that lived longer starts again at once. */
static void fpm_worker_script_ended(uint64_t started, bool served, int *quick_deaths)
{
#ifdef ZTS
	/* an opcache restart is waited for where the script starts, not paced here */
	if (!FPM_THREADS_ACTIVE() || fpm_worker.stop || fpm_worker.opcache_restart || fcgi_in_shutdown()) {
		return;
	}

	uint64_t lived = php_scheduler_now_ms() - started;
	uint64_t pause = 0;

	if (lived >= FPM_WORKER_QUICK_MS) {
		*quick_deaths = 0;
	} else {
		if (++*quick_deaths > 1) {
			int shift = MIN(*quick_deaths - 2, 6);
			pause = MIN((uint64_t) FPM_WORKER_PAUSE_FIRST_MS << shift, FPM_WORKER_PAUSE_MAX_MS);
		}
		if (!served) {
			pause = MAX(pause, FPM_WORKER_QUICK_MS - lived);
		}
	}

	/* a script that ends because it has to be restarted (see fpm_worker.restart) says nothing */
	if (!fpm_worker.restart) {
		zlog(ZLOG_WARNING, "child %d, thread %d: the worker script ended%s, starting it again", (int) getpid(),
			fpm_worker_thread_number, served ? "" : " before it served a request");
	}

	fpm_worker_pause(pause);
#else
	(void) started;
	(void) served;
	(void) quick_deaths;
#endif
}

/* php_request_startup() failed: the request that runs the worker script could not
 * be started. Without threads the child ends, as it always did. A thread cleans up
 * what it started and tries again after a pause; when it keeps failing the child is
 * given up, so that the master replaces it instead of the child running without the thread. */
static bool fpm_worker_start_failed(int failures)
{
	zlog(ZLOG_ERROR, "child %d, thread %d: could not start the request that runs the worker script (%d in a row)",
		(int) getpid(), fpm_worker_thread_number_or_zero(), failures);

	if (!FPM_THREADS_ACTIVE()) {
		return false;
	}

	/* It is half started; the shutdown undoes what the startup did. That runs the RSHUTDOWN of every
	 * module, also of those whose RINIT did not run: a module has to be able to take that, as
	 * after the failed startup of any request (mod_php does the same). */
	php_request_shutdown((void *) 0);
	fpm_worker_idle = false;

	if (failures >= FPM_WORKER_START_FAILURES_MAX) {
		zlog(ZLOG_ERROR, "child %d, thread %d: the request keeps failing to start, stopping the child", (int) getpid(),
			fpm_worker_thread_number_or_zero());
		fpm_worker_stop();
		return false;
	}

	fpm_worker_pause(MIN((uint64_t) FPM_WORKER_PAUSE_FIRST_MS << (failures - 1), FPM_WORKER_PAUSE_MAX_MS));
	return true;
}

void fpm_worker_run(fcgi_request *request, const char *script, int max_requests)
{
	fpm_worker.primary = request;
	/* with threads the child's counter has the limit, not each thread's */
	fpm_worker.counter.max_requests = FPM_THREADS_ACTIVE() ? 0 : max_requests;

	if (!FPM_THREADS_ACTIVE()) {
		/* what a suspended request leaves behind is the state between two requests */
		php_request_context_set_idle(fpm_worker_enter_idle, fpm_worker_leave_idle);
	}

	int quick_deaths = 0, start_failures = 0;

	while (!fpm_worker.stop) {
		zend_file_handle file_handle;

		/* the child is on its way out: do not boot the application for nothing */
		if (fcgi_in_shutdown()) {
			break;
		}

		/* a script that fails before calling php_worker_handle_request() answers on the plain path */
		fcgi_set_concurrent(0);

		if (fpm_worker.opcache_restart) {
			/* Booting right away would only block the restart again. Wait until
			 * it happened or there is something to do. */
			while (zend_accel_restart_is_pending() && !fcgi_in_shutdown()
					&& !fcgi_request_wait(request, 500)) {
			}
			fpm_worker.opcache_restart = false;
			if (fcgi_in_shutdown()) {
				break;
			}
		}

		fpm_worker.ready = false;
		fpm_worker.restart = false;
		fpm_worker.request = fpm_worker.primary;
		/* a script that is restarted records the state it boots into, whatever the one
		 * before it left behind (a request that failed to end does not record it) */
		fpm_worker.baseline = false;

		if (!fpm_worker_start_script_request()) {
			if (!fpm_worker_start_failed(++start_failures)) {
				break;
			}
			continue;
		}
		start_failures = 0;

		uint64_t booted = php_scheduler_now_ms();

		zend_stream_init_filename(&file_handle, script);
		EG(exit_status) = 0;
		php_execute_script(&file_handle);
		zend_destroy_file_handle(&file_handle);

		bool ready = fpm_worker.ready;
		bool served = fpm_worker.counter.requests > fpm_worker.requests_at_boot;

		fpm_worker_end_script_request();

		if (!ready && !fpm_worker.stop) {
			fpm_worker_fail_request(script);
		} else {
			fpm_worker_script_ended(booted, served, &quick_deaths);
		}
	}

	if (fpm_worker_requests_exhausted()) {
		fcgi_finish_request(request, 0);
	}

	/* the thread's scheduler (worker.concurrency above 1) is not reachable after this */
	php_scheduler_free();

	fpm_worker.request = fpm_worker.primary = NULL;
}

#ifdef ZTS
/*
 * worker.threads
 *
 * The child process stays what it is for the master: one pid, one scoreboard
 * record, one SIGQUIT. After the fork it starts worker.threads PHP threads. Each
 * runs fpm_worker_run() as the main thread does without threads: it boots its
 * own copy of the worker script, accepts connections on the pool's listening
 * socket and serves them, in fibers when worker.concurrency is above 1. The
 * threads do not know each other. They share only the process (the listening
 * socket, opcache, the helper thread pool, the scoreboard) and fpm_threads.
 *
 * Accepting: every thread accepts on the same descriptor, as the children of a
 * pool already do. The kernel gives each connection to one waiting thread, so
 * there is no acceptor thread and no hand-off. In the plain worker mode a thread
 * waits in accept() with the 500 ms receive timeout that the idle hook uses
 * (set once here, so a thread that has no hook yet wakes up too). With
 * worker.concurrency above 1 a thread polls the descriptor together with the
 * sockets of its requests and takes the connection without blocking; a thread
 * that loses the race gets EAGAIN, as a child does today.
 *
 * Stopping: the thread that decides the child ends (pm.max_requests, a failure
 * that cannot be repaired) sets the flag that SIGQUIT sets, fcgi_terminate().
 * Every thread then accepts nothing new, finishes the requests it has and ends.
 * The thread that takes SIGQUIT is of no consequence: with threads the handler only
 * sets the flag (it does not close the listening socket, see sig_soft_quit()), and
 * every thread sees it within 500 ms. This thread, which started the
 * others, waits for all of them and then returns to the code that shuts the
 * process down.
 *
 * A thread whose script fails does not take the others with it: a fatal error
 * is a bailout in that thread, which restarts its own script (see
 * fpm_worker_run()). A crash (a segmentation fault, an abort) ends the process.
 */

/*
 * Signals: the master sends SIGQUIT (the graceful stop) and the others to the child as a
 * process, and Zend forwards them to the handler that was installed before PHP started,
 * through a table that is filled per thread by zend_signal_activate() at the start of a
 * request. A thread that has not done that has an empty table, and the signal does what
 * it does by default there: ends the process, with a core dump for SIGQUIT. So the
 * threads of the pool never take them: they start with these signals blocked (the mask
 * is inherited, so there is no window at their start) and keep them blocked, and the
 * child's first thread, which waits for them unblocked, takes them. The handler only
 * sets a flag that every thread looks at. The timers of max_execution_time use a
 * real-time signal that is sent to the thread itself and stays unblocked.
 */
static void fpm_threads_signal_set(sigset_t *set)
{
	sigemptyset(set);
	sigaddset(set, SIGQUIT);
	sigaddset(set, SIGTERM);
	sigaddset(set, SIGINT);
	sigaddset(set, SIGHUP);
	sigaddset(set, SIGUSR1);
	sigaddset(set, SIGUSR2);
}

/* The first thread takes the signals for the child, so it needs the table filled. */
static void fpm_threads_signal_table(void)
{
#ifdef ZEND_SIGNALS
	zend_signal_activate();
	zend_signal_deactivate();
#endif
}

/* The stack of a PHP thread. The default of the platform is 8 MiB with glibc but 128 KiB
 * with musl, too small for the recursion of the compiler, preg, unserialize and json.
 * So it is set: the soft limit of the stack of the process (what the main thread of the
 * child has) when that is finite and larger, otherwise this; at most FPM_WORKER_THREAD_STACK_MAX,
 * a multiple of the page size (some systems refuse any other size). */
#define FPM_WORKER_THREAD_STACK_SIZE (8 * 1024 * 1024)
#define FPM_WORKER_THREAD_STACK_MAX (64 * 1024 * 1024)

static size_t fpm_threads_stack_size(void)
{
	size_t size = FPM_WORKER_THREAD_STACK_SIZE;
	struct rlimit limit;
	long page = sysconf(_SC_PAGESIZE);

	if (getrlimit(RLIMIT_STACK, &limit) == 0 && limit.rlim_cur != RLIM_INFINITY && limit.rlim_cur > size) {
		size = limit.rlim_cur > FPM_WORKER_THREAD_STACK_MAX ? FPM_WORKER_THREAD_STACK_MAX : (size_t) limit.rlim_cur;
	}
#ifdef PTHREAD_STACK_MIN
	if (size < PTHREAD_STACK_MIN) {
		size = PTHREAD_STACK_MIN;
	}
#endif
	if (page > 0) {
		size = (size + (size_t) page - 1) / (size_t) page * (size_t) page;
	}
	return size;
}

static void *fpm_threads_main(void *arg)
{
	fcgi_request *request;
	int number = fpm_request_thread_start() + 1;

	fpm_worker_thread_number = number;

	/* the engine's per thread storage; the thread leaves the pool when it ends */
	if (!ts_resource(0)) {
		zlog(ZLOG_ERROR, "child %d, thread %d could not start PHP, stopping the child", (int) getpid(), number);
		fcgi_terminate();
		goto ended;
	}

	/* the pool's php_value, php_admin_value and disable_functions: a thread starts from php.ini's values */
	fpm_php_apply_thread_ini();

	request = fpm_main_init_request(fpm_threads.listen_fd);

	zend_first_try {
		fpm_worker_run(request, fpm_threads.script, fpm_threads.max_requests);
	} zend_catch {
		zlog(ZLOG_ERROR, "child %d, thread %d ended with a fatal error outside a request, stopping the child", (int) getpid(), number);
		fcgi_terminate();
	} zend_end_try();

	fcgi_destroy_request(request);
	ts_free_thread();

ended:
	pthread_mutex_lock(&fpm_threads.lock);
	fpm_threads.running--;
	pthread_cond_broadcast(&fpm_threads.ended);
	pthread_mutex_unlock(&fpm_threads.lock);

	return NULL;
}

/* A fork from a thread (proc_open(), popen(), pcntl_fork()) leaves the new process with only
 * the forking thread, and with the locks as the other threads held them: such a lock would
 * never be released there. So the forking thread takes them, and both processes release
 * them. The child of a fork that continues to run PHP is not supported (the locks of the
 * engine, opcache and libc are not covered); fork and exec is. The offload pool does the
 * same for its own lock. */
static void fpm_threads_fork_prepare(void)
{
	pthread_mutex_lock(&fpm_threads.lock);
	fpm_request_fork_prepare();
	fpm_log_fork_prepare();
}

static void fpm_threads_fork_release(void)
{
	fpm_log_fork_release();
	fpm_request_fork_release();
	pthread_mutex_unlock(&fpm_threads.lock);
}

void fpm_worker_run_threads(int listen_fd, const char *script, int max_requests)
{
	int count = fpm_php_worker_threads();
	pthread_t *ids = pecalloc(count, sizeof(*ids), 1);
	pthread_attr_t attr;
	sigset_t blocked, previous;
	int started = 0;
	struct timeval timeout = {0, FCGI_IDLE_INTERVAL * 1000};

	fpm_threads.threads = count;
	fpm_threads.max_requests = max_requests;
	fpm_threads.listen_fd = listen_fd;
	fpm_threads.script = script;
	pthread_mutex_init(&fpm_threads.lock, NULL);
	pthread_cond_init(&fpm_threads.ended, NULL);
	if (pthread_atfork(fpm_threads_fork_prepare, fpm_threads_fork_release, fpm_threads_fork_release) != 0) {
		zlog(ZLOG_ERROR, "child %d, could not register the fork handlers, stopping the child", (int) getpid());
		fcgi_terminate();
		pefree(ids, 1);
		return;
	}

	/* A thread blocked in accept() gives up after this long, to see that the child has to stop.
	 * The option belongs to the open socket, which the master and the other children share; it
	 * only makes accept() return early, as the idle hook of FastCGI does (see fastcgi.c). */
	if (setsockopt(listen_fd, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof(timeout)) != 0) {
		zlog(ZLOG_SYSERROR, "child %d, could not set the accept timeout, stopping the child", (int) getpid());
		fcgi_terminate();
		pefree(ids, 1);
		return;
	}

	/* process wide, so before any thread: what a request leaves behind is the state
	 * between two requests. The IO provider is not: each thread's scheduler installs its own. */
	php_request_context_set_idle(fpm_worker_enter_idle, fpm_worker_leave_idle);
	/* this thread takes the signals the threads do not (see fpm_threads_signal_table()) */
	fpm_threads_signal_table();
	fpm_request_threads_init(count);
	fpm_threads.active = true;

	pthread_attr_init(&attr);
	if (pthread_attr_setstacksize(&attr, fpm_threads_stack_size()) != 0) {
		/* a thread with the platform's default stack could overflow it in the engine */
		zlog(ZLOG_ERROR, "child %d, could not set the stack size of the threads, stopping the child", (int) getpid());
		fcgi_terminate();
		goto done;
	}

	/* the threads inherit the mask: they never take the signals of the child */
	fpm_threads_signal_set(&blocked);
	pthread_sigmask(SIG_BLOCK, &blocked, &previous);

	for (int i = 0; i < count; i++) {
		pthread_mutex_lock(&fpm_threads.lock);
		fpm_threads.running++;
		pthread_mutex_unlock(&fpm_threads.lock);

		if (pthread_create(&ids[i], &attr, fpm_threads_main, NULL) != 0) {
			zlog(ZLOG_SYSERROR, "child %d, could not start thread %d of %d, stopping the child", (int) getpid(), i + 1, count);
			pthread_mutex_lock(&fpm_threads.lock);
			fpm_threads.running--;
			pthread_mutex_unlock(&fpm_threads.lock);
			fcgi_terminate();
			break;
		}
		started++;
	}

	pthread_sigmask(SIG_SETMASK, &previous, NULL);

	pthread_mutex_lock(&fpm_threads.lock);
	while (fpm_threads.running > 0) {
		pthread_cond_wait(&fpm_threads.ended, &fpm_threads.lock);
	}
	pthread_mutex_unlock(&fpm_threads.lock);

	for (int i = 0; i < started; i++) {
		pthread_join(ids[i], NULL);
	}

done:
	pthread_attr_destroy(&attr);
	pefree(ids, 1);
	fpm_threads.active = false;
}
#endif
