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

#ifndef PHP_SCHEDULER_H
#define PHP_SCHEDULER_H

#include "php.h"
#include "php_network.h"
#include "php_io_hooks.h"
#include "zend_fibers.h"

#ifndef PHP_WIN32

BEGIN_EXTERN_C()

/*
 * The scheduler: several requests of one PHP thread, each on its own fiber, one
 * running at a time. When the running request waits (an operation of the IO provider,
 * php_io_hooks.h: a socket, a sleep, a query) its request context is set aside
 * (php_request_context.h) and the next request that can run is continued. A request
 * that is not waiting holds the others up: nothing here preempts.
 *
 * It does not know FastCGI, a process manager or a scoreboard. The SAPI keeps the
 * protocol, how requests arrive and what "a request" is in its own terms; it
 * gives the scheduler the callbacks of php_scheduler_ops below. What the
 * scheduler owns:
 *
 *   - the run queue: a fixed number of slots, each holding one request in
 *     flight (its fiber, its request context, what it waits for)
 *   - parking a request on descriptors or a deadline and resuming it
 *   - the IO provider (php_io_hooks_ext_register(), owner "php_scheduler") that parks the
 *     running request on a Poll, a Timer, an Any of them, a WaitPid or a SigWait
 *     operation; the operations it cannot park (reads, writes, accept, connect, name
 *     resolution, fsync, or any wait where a fiber switch is not allowed) it answers
 *     Unsupported, and the core does them itself, blocking, as without a provider
 *   - max_execution_time per slice, request_terminate_timeout per request
 *   - calling the user's handler in the fiber, the response flush, the unwind
 *     of requests still in flight when the script ends
 *   - the warning for a request that runs without waiting and holds up others
 *
 * Per thread. All the state is thread local (ZEND_TLS), and so is the IO provider
 * (FG(io_hooks)): with threads, each PHP thread creates its own scheduler with
 * php_scheduler_init(), which installs its own provider while its loop runs, and runs its
 * own loop; the schedulers never meet. A thread that has no scheduler has no provider and
 * waits as it always did.
 *
 * The order in which a SAPI uses it, in the function that serves the script's
 * calls to its handle-request function:
 *
 *   php_scheduler_init(&ops, concurrency);                          once per thread, idempotent
 *   while (...) php_scheduler_handle_request(&fcc);                 runs until one request completed, or
 *                                                                   the SAPI is draining with nothing in flight
 *   php_scheduler_abort();                                          when the script ends: unwinds what is left
 *
 * One pass of php_scheduler_handle_request() is a loop of
 *
 *   is_draining() -> poll (requests' descriptors + poll_new()) -> tick()
 *   -> expire requests past terminate_timeout() -> resume requests whose wait is over
 *   -> accept() one new request and run it until it waits
 *
 * and ends when a request has completed. A request's life, in the callbacks:
 *
 *   accept() returns its slot ........ the SAPI has a request for a free slot
 *   bind() ........................... it becomes the running request (SAPI side)
 *   started() ........................ it is in flight (the fiber exists)
 *   read_request()  [in the fiber] ... read it; false: nothing for the script to do
 *   ... the user's handler runs, waits (suspend()/resume() around each wait) ...
 *   php_worker_request_complete()  ... in the fiber, so a slow client holds only itself
 *   response_end()  [in the fiber] ... the last of the response and its end: it can still wait
 *   finish()  [main context] ......... end it: access log, state back, close
 *
 * All callbacks run on the thread that owns the scheduler. Optional ones may be NULL.
 */

typedef struct _php_scheduler_slot php_scheduler_slot;

typedef struct _php_scheduler_ops {
	/* Called once per slot when the scheduler is created; returns the SAPI's own
	 * record for the slot (a connection handle, timestamps), seen again by every
	 * callback that has a slot, and with php_scheduler_slot_data(). */
	void *(*slot_init)(int index);
	/* Called once per slot when the scheduler is freed (php_scheduler_free()): the
	 * SAPI releases the record slot_init() returned. May be NULL. */
	void (*slot_free)(void *data);

	/* The SAPI wants no new requests and the ones in flight to finish (a stop, a
	 * restart, a shutdown). */
	bool (*is_draining)(void);
	/* Draining and nothing is in flight or pending: record how the script ends
	 * (stop the child, restart the script). The loop then returns false. */
	void (*drained)(void);
	/* A request was taken from a client but not read yet, so an answer is still
	 * owed to it; the loop does not end while this is true. May be NULL. */
	bool (*has_pending)(void);

	/* Adds, to fds, the descriptors new requests can arrive on, for the slots that
	 * are free, and returns how many (at most slot count + 1). draining: add only
	 * what is needed to finish pending ones. */
	unsigned int (*poll_new)(struct pollfd *fds, bool draining);
	/* poll() failed for another reason than a signal. The loop tries again; when it
	 * fails three times in a row the requests in flight are answered with a 500 and
	 * php_scheduler_handle_request() returns false, with the script marked unsafe to
	 * reuse if any was in flight. */
	void (*poll_failed)(void);
	/* After every poll; now is php_scheduler_now_ms(). For the SAPI's own timers
	 * (a connection that stays silent). May be NULL. */
	void (*tick)(uint64_t now_ms);
	/* Seconds a request may be in flight before it is ended on its own (the others
	 * go on); 0: no limit. May be NULL. */
	int (*terminate_timeout)(void);

	/* One of the descriptors poll_new() added is ready: try to take a request from
	 * it into a free slot. Returns the slot, or NULL when nothing is to be run
	 * (the client went away, the connection lost to another process, or a request
	 * is only partly there; it comes back when the descriptor is ready again). */
	php_scheduler_slot *(*accept)(const struct pollfd *ready);

	/* The request of the slot is about to start: make it the running request, leave
	 * the state between two requests. */
	void (*bind)(void *data);
	/* The fiber of the request could not be created (no stack for it): answer it,
	 * the request does not start and the slot stays free. Waits are not yielded
	 * while this runs. */
	void (*bind_failed)(void *data);
	/* The request has started: it is in flight now. May be NULL. */
	void (*started)(void *data);
	/* In the request's fiber, before the handler: read the request (a slow client
	 * gives way to the others). False: there is nothing for the script to do; the
	 * handler is not called and finish() follows. */
	bool (*read_request)(void *data);
	/* Around php_request_context_suspend()/resume() of the request: the SAPI's own
	 * per-request state that is not in the registry (suspend runs before the
	 * context is set aside, resume after it is back). */
	void (*suspend)(void *data);
	void (*resume)(void *data);
	/* In the request's fiber, after the handler returned and the response was
	 * completed in the engine (php_worker_request_complete(): shutdown functions,
	 * output buffers): write what is left of the response and mark its end. It
	 * can wait, as the handler can, so a client that has not taken the rest of the
	 * response yet holds up only itself; finish() cannot wait, and a write there
	 * that would block is dropped. Not called for a request that bailed out, was
	 * unwound or whose completion failed: finish() sends what there is. What the
	 * request writes once it has returned from here is not sent. May be NULL. */
	void (*response_end)(void *data);
	/* The request is over (done, or unwound). Runs in the main context, where
	 * nothing can wait (a write that would block is dropped): send what is left of
	 * the response, write the logs, put the SAPI's state back, return to the state
	 * between two requests. others_in_flight: other requests are suspended. */
	void (*finish)(void *data, bool others_in_flight);
	/* The request is going to be ended because it ran past terminate_timeout(): log
	 * it. May be NULL. */
	void (*expired)(void *data, int seconds);
	/* The application may be left half way through something (a fatal error, a
	 * request ended in the middle): do not reuse the script once the requests in
	 * flight are finished. */
	void (*script_unsafe)(void);

	/* Warnings. blocking_limit_ms() is the longest a request may run without
	 * waiting while others are in flight (0: never warn); blocking_warning() says
	 * a request exceeded it and how many it held up. wait_not_yielding() is told,
	 * once per request, that a wait could not give way (a fiber switch is not
	 * allowed, e.g. in a destructor). All may be NULL. */
	int (*blocking_limit_ms)(void);
	void (*blocking_warning)(void *data, uint64_t took_ms, int held_up);
	void (*wait_not_yielding)(void *data);
} php_scheduler_ops;

/* Creates the scheduler of the calling thread, with slots for concurrency
 * requests, and calls slot_init for each. Returns true when it was created,
 * false when it already existed (ops and concurrency are then ignored). The IO
 * provider is installed by php_scheduler_handle_request(), while the loop runs. */
PHPAPI bool php_scheduler_init(const php_scheduler_ops *ops, int concurrency);

/* Frees the scheduler of the calling thread: its slots, the contexts of their requests and,
 * through slot_free, the SAPI's records. For a thread that ends, whose state nothing can
 * reach afterwards. No request may be in flight. A later php_scheduler_init() creates it
 * again. */
PHPAPI void php_scheduler_free(void);

/* Serves requests until one has completed (true) or the SAPI is draining and
 * nothing is in flight (false); also false when poll() keeps failing (see
 * poll_failed) and when another IO provider is installed on the thread (an Error is thrown).
 * fcc is what each request runs. */
PHPAPI bool php_scheduler_handle_request(zend_fcall_info_cache *fcc);

/* The script ends: every request still in flight is unwound and finished (it
 * answers 500 if its headers are not sent). Safe to call without a scheduler. */
PHPAPI void php_scheduler_abort(void);

/* Milliseconds from a monotonic clock. */
PHPAPI uint64_t php_scheduler_now_ms(void);

/* The slots of the calling thread's scheduler, for the SAPI's callbacks. */
PHPAPI int php_scheduler_slot_count(void);
PHPAPI php_scheduler_slot *php_scheduler_slot_at(int index);
PHPAPI void *php_scheduler_slot_data(const php_scheduler_slot *slot);
/* True while the slot's request is in flight. */
PHPAPI bool php_scheduler_slot_active(const php_scheduler_slot *slot);
/* Requests in flight. */
PHPAPI int php_scheduler_in_flight(void);

END_EXTERN_C()

#endif /* PHP_WIN32 */

/* On Windows there is no scheduler: FPM is POSIX only, and so is the use the scheduler is
 * built for. php_scheduler.c compiles to nothing there. */

#endif /* PHP_SCHEDULER_H */
