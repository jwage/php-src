	/* (c) 2007,2008 Andrei Nigmatulin */

#ifndef FPM_REQUEST_H
#define FPM_REQUEST_H 1

#include <stdbool.h>
#include <time.h>
#include <sys/time.h>
#ifdef HAVE_TIMES
# include <sys/times.h>
#endif

/* hanging in accept() */
void fpm_request_accepting(void);
/* no request is in flight in a child that accepts only ready connections: back to "accepting" */
void fpm_request_stage_idle(void);
/* start reading fastcgi request from very first byte */
void fpm_request_reading_headers(void);
/* not a stage really but a point in the php code, where all request params have become known to sapi */
void fpm_request_info(void);
/* the script is executing */
void fpm_request_executing(void);
/* request ended: script response have been sent to web server */
void fpm_request_end(void);

/* What the access log reads about the request from the scoreboard, kept per
 * request by a child that serves several at once. */
typedef struct {
	struct timeval accepted;
	time_t accepted_epoch;
#ifdef HAVE_TIMES
	struct tms cpu_accepted;
#endif
} fpm_request_timing;

void fpm_request_timing_now(fpm_request_timing *timing);
/* puts the timing of this request into the scoreboard, with its request information */
void fpm_request_timing_apply(const fpm_request_timing *timing);
/* A child that serves several requests at once marks, now and then, that its request loop is
 * running; the master ends the child when the loop stops for longer than request_terminate_timeout
 * (a request that never gives way). fpm_request_loop_stop() says it is not running. */
void fpm_request_loop_tick(void);
void fpm_request_loop_stop(void);
/* request processed: cleaning current request */
void fpm_request_finished(void);

/* A child that runs several PHP threads (worker.threads): the scoreboard record of
 * the child follows what the threads do together, see fpm_request.c. */
void fpm_request_threads_init(int threads);
/* the calling thread takes part; returns its index, 0 for the first */
int fpm_request_thread_start(void);
/* a thread forks with the lock of the pool held, so that the new process does not get it
 * held by a thread that does not exist there; both processes release it */
void fpm_request_fork_prepare(void);
void fpm_request_fork_release(void);
/* a request of the calling thread starts (+1) or ends (-1); 0 only publishes what the threads do together */
void fpm_request_thread_busy(int delta);

struct fpm_scoreboard_proc_s;
/* A copy of what the access log reports about the request that just ended in this
 * thread. False when the record cannot be read. */
bool fpm_request_snapshot(struct fpm_scoreboard_proc_s *out);

struct fpm_child_s;
struct timeval;

void fpm_request_check_timed_out(struct fpm_child_s *child, struct timeval *tv, int terminate_timeout, int slowlog_timeout, int track_finished);
int fpm_request_is_idle(struct fpm_child_s *child);
const char *fpm_request_get_stage_name(int stage);
int fpm_request_last_activity(struct fpm_child_s *child, struct timeval *tv);

enum fpm_request_stage_e {
	FPM_REQUEST_CREATING,
	FPM_REQUEST_ACCEPTING,
	FPM_REQUEST_READING_HEADERS,
	FPM_REQUEST_INFO,
	FPM_REQUEST_EXECUTING,
	FPM_REQUEST_END,
	FPM_REQUEST_FINISHED
};

#endif
