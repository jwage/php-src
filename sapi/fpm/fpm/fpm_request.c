	/* (c) 2007,2008 Andrei Nigmatulin */
#ifdef HAVE_TIMES
#include <sys/times.h>
#endif

#include "fpm_config.h"

#include "fpm.h"
#include "fpm_php.h"
#include "fpm_str.h"
#include "fpm_clock.h"
#include "fpm_conf.h"
#include "fpm_trace.h"
#include "fpm_php_trace.h"
#include "fpm_process_ctl.h"
#include "fpm_children.h"
#include "fpm_scoreboard.h"
#include "fpm_status.h"
#include "fpm_request.h"
#include "fpm_log.h"

#include "zlog.h"

#ifdef ZTS
# include <pthread.h>
#endif

/*
 * A child with several PHP threads (worker.threads) has one scoreboard record, as
 * every child has, but many requests at once. The record shows the child as a whole:
 * "accepting" while no thread runs a request, otherwise "executing", with the start
 * of the oldest request in flight, which is what request_terminate_timeout and the
 * status page measure. What the access log needs about one request (its URI, its
 * duration, its memory) cannot be taken from a record that every thread writes, so
 * each thread keeps its own copy of the record, writes the request's fields to that
 * and shows the latest in the shared one.
 */
#ifdef ZTS
static struct {
	int threads;
	pthread_mutex_t lock;
	/* by thread index: its requests in flight and when the oldest of them began */
	int *inflight;
	struct timeval *since;
	time_t *since_epoch;
	/* by thread index: the record of its latest request, which names the request when it is the oldest */
	struct fpm_scoreboard_proc_s *identity;
	/* by thread index: when its request loop ran last, zero while it does not run (worker.concurrency above 1) */
	struct timeval *loop_tick;
	int next_index;
} fpm_request_pool; /* process wide: sized before the threads start, then guarded by lock */

ZEND_TLS int fpm_request_index = -1;
ZEND_TLS struct fpm_scoreboard_proc_s fpm_request_record;

# define FPM_REQUEST_THREADED() (fpm_request_pool.threads > 1)
#else
# define FPM_REQUEST_THREADED() 0
#endif

static const char *requests_stages[] = {
	[FPM_REQUEST_CREATING]        = "Creating",
	[FPM_REQUEST_ACCEPTING]       = "Idle",
	[FPM_REQUEST_READING_HEADERS] = "Reading headers",
	[FPM_REQUEST_INFO]            = "Getting request information",
	[FPM_REQUEST_EXECUTING]       = "Running",
	[FPM_REQUEST_END]             = "Ending",
	[FPM_REQUEST_FINISHED]        = "Finishing",
};

const char *fpm_request_get_stage_name(int stage) {
	return requests_stages[stage];
}

#ifdef ZTS
void fpm_request_threads_init(int threads)
{
	fpm_request_pool.threads = threads;
	fpm_request_pool.inflight = pecalloc(threads, sizeof(int), 1);
	fpm_request_pool.since = pecalloc(threads, sizeof(struct timeval), 1);
	fpm_request_pool.since_epoch = pecalloc(threads, sizeof(time_t), 1);
	fpm_request_pool.identity = pecalloc(threads, sizeof(struct fpm_scoreboard_proc_s), 1);
	fpm_request_pool.loop_tick = pecalloc(threads, sizeof(struct timeval), 1);
	pthread_mutex_init(&fpm_request_pool.lock, NULL);
}

void fpm_request_fork_prepare(void)
{
	pthread_mutex_lock(&fpm_request_pool.lock);
}

void fpm_request_fork_release(void)
{
	pthread_mutex_unlock(&fpm_request_pool.lock);
}

int fpm_request_thread_start(void)
{
	pthread_mutex_lock(&fpm_request_pool.lock);
	fpm_request_index = fpm_request_pool.next_index++ % fpm_request_pool.threads;
	pthread_mutex_unlock(&fpm_request_pool.lock);

	return fpm_request_index;
}

/* what names a request in the shared record */
static void fpm_request_copy_identity(struct fpm_scoreboard_proc_s *to, const struct fpm_scoreboard_proc_s *from)
{
	memcpy(to->request_uri, from->request_uri, sizeof(to->request_uri));
	memcpy(to->query_string, from->query_string, sizeof(to->query_string));
	memcpy(to->request_method, from->request_method, sizeof(to->request_method));
	memcpy(to->script_filename, from->script_filename, sizeof(to->script_filename));
	memcpy(to->auth_user, from->auth_user, sizeof(to->auth_user));
	to->content_length = from->content_length;
}

/* the thread whose request in flight began first, or -1; the caller holds the pool lock */
static int fpm_request_oldest(void)
{
	int oldest = -1;

	for (int n = 0; n < fpm_request_pool.threads; n++) {
		if (fpm_request_pool.inflight[n] > 0 && (oldest < 0 || timercmp(&fpm_request_pool.since[n], &fpm_request_pool.since[oldest], <))) {
			oldest = n;
		}
	}
	return oldest;
}

/* The thread's request fields go into the shared record, where the status page and the
 * master read them. The record names the oldest request in flight, which is the one
 * request_terminate_timeout is measured on, so the fields of the other threads' requests
 * only go there when no request is in flight: then it is the latest one that ended. */
static void fpm_request_share(const struct fpm_scoreboard_proc_s *record)
{
	struct fpm_scoreboard_proc_s *shared;
	int i = fpm_request_index;

	pthread_mutex_lock(&fpm_request_pool.lock);
	if (i >= 0) {
		fpm_request_copy_identity(&fpm_request_pool.identity[i], record);
	}
	int oldest = fpm_request_oldest();

	shared = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (shared == NULL) {
		pthread_mutex_unlock(&fpm_request_pool.lock);
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}
	if (oldest < 0 || oldest == i) {
		fpm_request_copy_identity(shared, record);
	}
	shared->duration = record->duration;
	shared->memory = record->memory;
# ifdef HAVE_TIMES
	shared->cpu_duration = record->cpu_duration;
	shared->last_request_cpu = record->last_request_cpu;
# endif
	fpm_scoreboard_proc_release(shared);
	pthread_mutex_unlock(&fpm_request_pool.lock);
}

void fpm_request_thread_busy(int delta)
{
	struct fpm_scoreboard_proc_s *shared;
	struct timeval now;
	int i = fpm_request_index, oldest;

	if (!FPM_REQUEST_THREADED() || i < 0) {
		return;
	}

	fpm_clock_get(&now);

	pthread_mutex_lock(&fpm_request_pool.lock);
	if (delta > 0) {
		if (fpm_request_pool.inflight[i]++ == 0) {
			fpm_request_pool.since[i] = now;
			fpm_request_pool.since_epoch[i] = time(NULL);
			/* what the previous request of the thread was is not what this one is */
			fpm_request_pool.identity[i].request_uri[0] = '\0';
			fpm_request_pool.identity[i].request_method[0] = '\0';
			fpm_request_pool.identity[i].script_filename[0] = '\0';
			fpm_request_pool.identity[i].query_string[0] = '\0';
			fpm_request_pool.identity[i].auth_user[0] = '\0';
			fpm_request_pool.identity[i].content_length = 0;
		}
	} else if (delta < 0 && fpm_request_pool.inflight[i] > 0 && --fpm_request_pool.inflight[i] == 0) {
		fpm_request_pool.since[i] = (struct timeval) {0, 0};
	}

	oldest = fpm_request_oldest();

	shared = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (shared == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
	} else {
		if (oldest < 0) {
			shared->request_stage = FPM_REQUEST_ACCEPTING;
		} else {
			shared->request_stage = FPM_REQUEST_EXECUTING;
			shared->accepted = fpm_request_pool.since[oldest];
			shared->accepted_epoch = fpm_request_pool.since_epoch[oldest];
			fpm_request_copy_identity(shared, &fpm_request_pool.identity[oldest]);
		}
		shared->tv = now;
		fpm_scoreboard_proc_release(shared);
	}
	pthread_mutex_unlock(&fpm_request_pool.lock);
}

bool fpm_request_snapshot(struct fpm_scoreboard_proc_s *out)
{
	struct fpm_scoreboard_proc_s *proc;

	if (FPM_REQUEST_THREADED()) {
		*out = fpm_request_record;
		return true;
	}

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (!proc) {
		return false;
	}
	*out = *proc;
	fpm_scoreboard_proc_release(proc);
	return true;
}

static struct fpm_scoreboard_proc_s *fpm_request_acquire(void)
{
	if (FPM_REQUEST_THREADED()) {
		return &fpm_request_record;
	}
	return fpm_scoreboard_proc_acquire(NULL, -1, 0);
}

static void fpm_request_release(struct fpm_scoreboard_proc_s *proc)
{
	if (FPM_REQUEST_THREADED()) {
		fpm_request_share(proc);
		return;
	}
	fpm_scoreboard_proc_release(proc);
}
#else
void fpm_request_threads_init(int threads) {}
int fpm_request_thread_start(void) { return 0; }
void fpm_request_fork_prepare(void) {}
void fpm_request_fork_release(void) {}
void fpm_request_thread_busy(int delta) {}

bool fpm_request_snapshot(struct fpm_scoreboard_proc_s *out)
{
	struct fpm_scoreboard_proc_s *proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);

	if (!proc) {
		return false;
	}
	*out = *proc;
	fpm_scoreboard_proc_release(proc);
	return true;
}

# define fpm_request_acquire() fpm_scoreboard_proc_acquire(NULL, -1, 0)
# define fpm_request_release(proc) fpm_scoreboard_proc_release(proc)
#endif

void fpm_request_accepting(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;

	fpm_clock_get(&now);

	if (FPM_REQUEST_THREADED()) {
		/* the shared record says "accepting" when no thread runs a request: fpm_request_thread_busy() */
		proc = fpm_request_acquire();
		proc->request_stage = FPM_REQUEST_ACCEPTING;
		proc->tv = now;
		return;
	}

	fpm_scoreboard_update_begin(NULL);

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_ACCEPTING;
	proc->tv = now;
	fpm_scoreboard_proc_release(proc);

	/* idle++, active-- */
	fpm_scoreboard_update_commit(1, -1, 0, 0, 0, 0, 0, 0, FPM_SCOREBOARD_ACTION_INC, NULL);
}

/* A child that runs requests side by side (worker.concurrency above 1) accepts a connection only
 * once one is ready, so after its last request ended no accept call runs that would put the record
 * back to "accepting": the child stayed "finishing" for ever, never idle for pm = dynamic and
 * ondemand, which then never trimmed or reaped it. Only the stage and the time of the last
 * activity change: the counters of the pool were settled by the hooks of each request. */
void fpm_request_stage_idle(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;

	if (FPM_REQUEST_THREADED()) {
		/* the shared record says "accepting" when no thread runs a request */
		fpm_request_thread_busy(0);
		return;
	}

	fpm_clock_get(&now);

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_ACCEPTING;
	proc->tv = now;
	fpm_scoreboard_proc_release(proc);
}

#ifdef ZTS
/* The record has one mark for the child, and the master ends the child when the mark is older
 * than request_terminate_timeout, which is a request that never gives way in any thread: the
 * other threads' loops go on running and must not keep the mark fresh. So each thread keeps
 * its own mark, and the record shows the oldest of the marks of the threads whose loop runs
 * (zero when none does). A thread that is stuck keeps its mark where it was, and the child is
 * ended with the requests of every thread, as for a request that does not give way with
 * request_terminate_timeout and no concurrency. */
static void fpm_request_loop_mark(const struct timeval *mark)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval oldest = {0, 0};

	pthread_mutex_lock(&fpm_request_pool.lock);
	fpm_request_pool.loop_tick[fpm_request_index] = *mark;
	for (int n = 0; n < fpm_request_pool.threads; n++) {
		const struct timeval *tick = &fpm_request_pool.loop_tick[n];

		if ((tick->tv_sec || tick->tv_usec) && ((!oldest.tv_sec && !oldest.tv_usec) || timercmp(tick, &oldest, <))) {
			oldest = *tick;
		}
	}

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (proc == NULL) {
		pthread_mutex_unlock(&fpm_request_pool.lock);
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}
	proc->loop_tick = oldest;
	fpm_scoreboard_proc_release(proc);
	pthread_mutex_unlock(&fpm_request_pool.lock);
}
#endif

void fpm_request_loop_tick(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;

	fpm_clock_get(&now);

#ifdef ZTS
	if (FPM_REQUEST_THREADED() && fpm_request_index >= 0) {
		fpm_request_loop_mark(&now);
		return;
	}
#endif

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->loop_tick = now;
	fpm_scoreboard_proc_release(proc);
}

void fpm_request_loop_stop(void)
{
	struct fpm_scoreboard_proc_s *proc;

#ifdef ZTS
	if (FPM_REQUEST_THREADED() && fpm_request_index >= 0) {
		const struct timeval stopped = {0, 0};

		fpm_request_loop_mark(&stopped);
		return;
	}
#endif

	proc = fpm_scoreboard_proc_acquire(NULL, -1, 0);
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->loop_tick.tv_sec = 0;
	proc->loop_tick.tv_usec = 0;
	fpm_scoreboard_proc_release(proc);
}

void fpm_request_reading_headers(void)
{
	struct fpm_scoreboard_proc_s *proc;

	struct timeval now;
	clock_t now_epoch;
#ifdef HAVE_TIMES
	struct tms cpu;
#endif

	fpm_clock_get(&now);
	now_epoch = time(NULL);
#ifdef HAVE_TIMES
	times(&cpu);
#endif

	if (FPM_REQUEST_THREADED()) {
		struct fpm_scoreboard_proc_s *shared;

		/* the request is counted in the shared record, its fields are the thread's own */
		fpm_scoreboard_update_begin(NULL);
		shared = fpm_scoreboard_proc_acquire(NULL, -1, 0);
		if (shared) {
			shared->requests++;
			fpm_scoreboard_proc_release(shared);
		}
		fpm_scoreboard_update_commit(0, 0, 0, 0, 1, 0, 0, 0, FPM_SCOREBOARD_ACTION_INC, NULL);
	} else {
		fpm_scoreboard_update_begin(NULL);
	}

	proc = fpm_request_acquire();
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_READING_HEADERS;
	proc->tv = now;
	proc->accepted = now;
	proc->accepted_epoch = now_epoch;
#ifdef HAVE_TIMES
	proc->cpu_accepted = cpu;
#endif
	if (!FPM_REQUEST_THREADED()) {
		proc->requests++;
	}
	proc->request_uri[0] = '\0';
	proc->request_method[0] = '\0';
	proc->script_filename[0] = '\0';
	proc->query_string[0] = '\0';
	proc->auth_user[0] = '\0';
	proc->content_length = 0;
	if (FPM_REQUEST_THREADED()) {
		return;
	}
	fpm_scoreboard_proc_release(proc);

	/* idle--, active++, request++ */
	fpm_scoreboard_update_commit(-1, 1, 0, 0, 1, 0, 0, 0, FPM_SCOREBOARD_ACTION_INC, NULL);
}

void fpm_request_info(void)
{
	struct fpm_scoreboard_proc_s *proc;
	char *request_uri = fpm_php_request_uri();
	char *request_method = fpm_php_request_method();
	char *script_filename = fpm_php_script_filename();
	char *query_string = fpm_php_query_string();
	char *auth_user = fpm_php_auth_user();
	size_t content_length = fpm_php_content_length();
	struct timeval now;

	fpm_clock_get(&now);

	proc = fpm_request_acquire();
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_INFO;
	proc->tv = now;

	if (request_uri) {
		strlcpy(proc->request_uri, request_uri, sizeof(proc->request_uri));
	}

	if (request_method) {
		strlcpy(proc->request_method, request_method, sizeof(proc->request_method));
	}

	if (query_string) {
		strlcpy(proc->query_string, query_string, sizeof(proc->query_string));
	}

	if (auth_user) {
		strlcpy(proc->auth_user, auth_user, sizeof(proc->auth_user));
	}

	proc->content_length = content_length;

	/* if cgi.fix_pathinfo is set to "1" and script cannot be found (404)
		the sapi_globals.request_info.path_translated is set to NULL */
	if (script_filename) {
		strlcpy(proc->script_filename, script_filename, sizeof(proc->script_filename));
	}

	fpm_request_release(proc);
}

void fpm_request_timing_now(fpm_request_timing *timing)
{
	fpm_clock_get(&timing->accepted);
	timing->accepted_epoch = time(NULL);
#ifdef HAVE_TIMES
	times(&timing->cpu_accepted);
#endif
}

void fpm_request_timing_apply(const fpm_request_timing *timing)
{
	struct fpm_scoreboard_proc_s *proc = fpm_request_acquire();

	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}
	proc->accepted = timing->accepted;
	proc->accepted_epoch = timing->accepted_epoch;
#ifdef HAVE_TIMES
	proc->cpu_accepted = timing->cpu_accepted;
#endif
	fpm_request_release(proc);
}

void fpm_request_executing(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;

	fpm_clock_get(&now);

	proc = fpm_request_acquire();
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_EXECUTING;
	proc->tv = now;
	fpm_request_release(proc);
}

void fpm_request_end(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;
#ifdef HAVE_TIMES
	struct tms cpu;
#endif
	size_t memory = zend_memory_peak_usage(1);

	fpm_clock_get(&now);
#ifdef HAVE_TIMES
	times(&cpu);
#endif

	proc = fpm_request_acquire();
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}
	proc->request_stage = FPM_REQUEST_FINISHED;
	proc->tv = now;
	timersub(&now, &proc->accepted, &proc->duration);
#ifdef HAVE_TIMES
	timersub(&proc->tv, &proc->accepted, &proc->cpu_duration);
	proc->last_request_cpu.tms_utime = cpu.tms_utime - proc->cpu_accepted.tms_utime;
	proc->last_request_cpu.tms_stime = cpu.tms_stime - proc->cpu_accepted.tms_stime;
	proc->last_request_cpu.tms_cutime = cpu.tms_cutime - proc->cpu_accepted.tms_cutime;
	proc->last_request_cpu.tms_cstime = cpu.tms_cstime - proc->cpu_accepted.tms_cstime;
#endif
	proc->memory = memory;
	fpm_request_release(proc);

	/* memory_peak; commit releases the writer lock, so take it first (threads and children write here at once) */
	fpm_scoreboard_update_begin(NULL);
	fpm_scoreboard_update_commit(-1, -1, -1, -1, -1, -1, -1, proc->memory, FPM_SCOREBOARD_ACTION_SET, NULL);
}

void fpm_request_finished(void)
{
	struct fpm_scoreboard_proc_s *proc;
	struct timeval now;

	fpm_clock_get(&now);

	proc = fpm_request_acquire();
	if (proc == NULL) {
		zlog(ZLOG_WARNING, "failed to acquire proc scoreboard");
		return;
	}

	proc->request_stage = FPM_REQUEST_FINISHED;
	proc->tv = now;
	fpm_request_release(proc);
}

void fpm_request_check_timed_out(struct fpm_child_s *child, struct timeval *now, int terminate_timeout, int slowlog_timeout, int track_finished) /* {{{ */
{
	struct fpm_scoreboard_proc_s proc, *proc_p;

	proc_p = fpm_scoreboard_proc_acquire(child->wp->scoreboard, child->scoreboard_i, 1);
	if (!proc_p) {
		zlog(ZLOG_NOTICE, "failed to acquire scoreboard");
		return;
	}

	proc = *proc_p;
	fpm_scoreboard_proc_release(proc_p);

	if (fpm_php_worker_pool_is_concurrent(child->wp)) {
		/* A child that serves requests side by side keeps no per-request entry in the
		 * scoreboard (the record is the child's, and what it says belongs to whichever request
		 * ended last), and it ends a request that waits for too long itself. What it cannot
		 * do is end a request that never gives way: it does not get to look. Its request loop
		 * marks that it runs, so a loop that has stopped for that long is a request that is
		 * overdue, and the child is ended with every request it holds. The slow log needs the
		 * request that runs, which a backtrace of the process cannot tell. */
		if (terminate_timeout && (proc.loop_tick.tv_sec || proc.loop_tick.tv_usec)) {
			struct timeval silent;

			timersub(now, &proc.loop_tick, &silent);
			if (silent.tv_sec >= terminate_timeout) {
				fpm_pctl_kill(child->pid, FPM_PCTL_TERM);

				zlog(ZLOG_WARNING, "[pool %s] child %d, a request did not give way for %d.%06d sec, terminating the child (request_terminate_timeout)",
					child->wp->config->name, (int) child->pid, (int) silent.tv_sec, (int) silent.tv_usec);
			}
		}
		return;
	}

#if HAVE_FPM_TRACE
	if (child->slow_logged.tv_sec) {
		if (child->slow_logged.tv_sec != proc.accepted.tv_sec || child->slow_logged.tv_usec != proc.accepted.tv_usec) {
			child->slow_logged.tv_sec = 0;
			child->slow_logged.tv_usec = 0;
		}
	}
#endif

	if (proc.request_stage > FPM_REQUEST_ACCEPTING && ((proc.request_stage < FPM_REQUEST_END) || track_finished)) {
		char purified_script_filename[sizeof(proc.script_filename)];
		struct timeval tv;

		timersub(now, &proc.accepted, &tv);

#if HAVE_FPM_TRACE
		if (child->slow_logged.tv_sec == 0 && slowlog_timeout && child->wp->config->worker_threads <= 1 &&
				proc.request_stage == FPM_REQUEST_EXECUTING && tv.tv_sec >= slowlog_timeout) {

			str_purify_filename(purified_script_filename, proc.script_filename, sizeof(proc.script_filename));

			child->slow_logged = proc.accepted;
			child->tracer = fpm_php_trace;

			fpm_trace_signal(child->pid);

			zlog(ZLOG_WARNING, "[pool %s] child %d, script '%s' (request: \"%s %s%s%s\") executing too slow (%d.%06d sec), logging",
				child->wp->config->name, (int) child->pid, purified_script_filename, proc.request_method, proc.request_uri,
				(proc.query_string[0] ? "?" : ""), proc.query_string,
				(int) tv.tv_sec, (int) tv.tv_usec);
		}
		else
#endif
		if (terminate_timeout && tv.tv_sec >= terminate_timeout) {
			str_purify_filename(purified_script_filename, proc.script_filename, sizeof(proc.script_filename));
			fpm_pctl_kill(child->pid, FPM_PCTL_TERM);

			zlog(ZLOG_WARNING, "[pool %s] child %d, script '%s' (request: \"%s %s%s%s\") execution timed out (%d.%06d sec), terminating",
				child->wp->config->name, (int) child->pid, purified_script_filename, proc.request_method, proc.request_uri,
				(proc.query_string[0] ? "?" : ""), proc.query_string,
				(int) tv.tv_sec, (int) tv.tv_usec);
		}
	}
}
/* }}} */

int fpm_request_is_idle(struct fpm_child_s *child) /* {{{ */
{
	struct fpm_scoreboard_proc_s *proc;

	/* no need in atomicity here */
	proc = fpm_scoreboard_proc_get_from_child(child);
	if (!proc) {
		return 0;
	}

	return proc->request_stage == FPM_REQUEST_ACCEPTING;
}
/* }}} */

int fpm_request_last_activity(struct fpm_child_s *child, struct timeval *tv) /* {{{ */
{
	struct fpm_scoreboard_proc_s *proc;

	if (!tv) return -1;

	proc = fpm_scoreboard_proc_get_from_child(child);
	if (!proc) {
		return -1;
	}

	*tv = proc->tv;

	return 1;
}
/* }}} */
