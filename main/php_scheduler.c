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
 * The scheduler of the requests of one PHP thread, see php_scheduler.h.
 *
 * With several requests per thread each runs on its own C and VM stack (a
 * fiber). When PHP is about to wait for a socket or sleeps, the request's global
 * state is set aside and another request runs. Only one runs at a time.
 *
 * Objects, statics and globals of the application are shared by the requests in
 * flight. A wait that does not go through the IO provider (a library that blocks
 * on its own) holds the others up like any other computation.
 */

#include "php.h"
#include "php_main.h"
#include "php_ini.h"
#include "SAPI.h"
#include "zend_exceptions.h"
#include "zend_hrtime.h"
#include "php_network.h"
#include "php_io_hooks.h"
#include "php_io_hooks_ext.h"
#include "php_request_context.h"
#include "php_worker.h"
#include "php_scheduler.h"
#include "php_offload.h"

/* The scheduler is an IO provider (php_io_hooks.h); nothing to build on Windows, where the
 * requests of a SAPI are not interleaved. */
#ifndef PHP_WIN32

#include <errno.h>
#include <sys/socket.h>
#include <netdb.h>

struct _php_scheduler_slot {
	/* the SAPI's record, from slot_init() */
	void *data;
	bool active;
	bool done;
	bool bailed;
	bool aborting;
	/* when the request started, and how long it has run: max_execution_time
	 * counts what it ran, not what it waited */
	uint64_t started;
	/* when the request last got the thread's attention */
	uint64_t blocking_start;
	uint64_t executed;

	zend_fiber_context fiber;
	/* where to continue it, and where it goes back to */
	zend_fiber_context *fiber_resume;
	zend_fiber_context *fiber_caller;
	zend_fcall_info_cache fcc;

	/* what it is waiting for */
	struct pollfd *fds;
	unsigned int nfds;
	uint64_t deadline;
	int wait_result;

	/* the state of the request while it is suspended */
	php_request_context *request_ctx;
	/* said, for this request, that it waited without letting others run */
	bool blocked_logged;
};

/* Every variable of this file belongs to one thread's scheduler, so it is ZEND_TLS. */
ZEND_TLS struct {
	const php_scheduler_ops *ops;
	php_scheduler_slot *slots;
	int size;
	int active;
	php_scheduler_slot *current;
	/* a request is being ended in the main context, where nothing can be waited for */
	bool finishing;
	/* the scheduler's IO provider of this thread (php_io_hooks_ext_register()) */
	php_io_hooks hooks;
} php_scheduler_state;

/* the longest the loop waits for anything, so that tick() and the timeouts of
 * requests that wait without a deadline are looked at regularly */
#define PHP_SCHEDULER_POLL_INTERVAL_MS 500

/* the VM stack of a request starts with one page of this size, as the stack of a fiber */
#define PHP_SCHEDULER_VM_STACK_PAGE_SIZE (16 * 1024)

/* poll() failing this many times in a row (for another reason than a signal) is not
 * transient */
#define PHP_SCHEDULER_POLL_FAILURES_MAX 3

/* The frame a request's fiber starts in. Code that runs before the request's own function
 * (reading the request) raises errors and warnings, which name the active function: it needs
 * a name, or they dereference NULL. The name is an immutable string, not allocated. */
static struct {
	zend_refcounted_h gc;
	zend_ulong h;
	size_t len;
	char val[16];
} php_scheduler_frame_name = {
	{2, {GC_STRING | ((IS_STR_INTERNED | IS_STR_PERMANENT) << GC_FLAGS_SHIFT)}},
	0, sizeof("{scheduler}") - 1, "{scheduler}"
};

ZEND_TLS zend_function php_scheduler_frame = {ZEND_INTERNAL_FUNCTION};

PHPAPI uint64_t php_scheduler_now_ms(void)
{
	return zend_hrtime() / 1000000;
}

PHPAPI int php_scheduler_slot_count(void)
{
	return php_scheduler_state.size;
}

PHPAPI php_scheduler_slot *php_scheduler_slot_at(int index)
{
	ZEND_ASSERT(index >= 0 && index < php_scheduler_state.size);

	return &php_scheduler_state.slots[index];
}

PHPAPI void *php_scheduler_slot_data(const php_scheduler_slot *slot)
{
	return slot->data;
}

PHPAPI bool php_scheduler_slot_active(const php_scheduler_slot *slot)
{
	return slot->active;
}

PHPAPI int php_scheduler_in_flight(void)
{
	return php_scheduler_state.active;
}

/* A request that computes for a long time holds up the others of its thread,
 * which nothing else in the log would show. */
static void php_scheduler_check_blocking(php_scheduler_slot *slot)
{
	const php_scheduler_ops *ops = php_scheduler_state.ops;
	int limit = ops->blocking_limit_ms ? ops->blocking_limit_ms() : 0;

	if (limit > 0 && php_scheduler_state.active > 1) {
		uint64_t took = php_scheduler_now_ms() - slot->blocking_start;

		if (took >= (uint64_t) limit && ops->blocking_warning) {
			ops->blocking_warning(slot->data, took, php_scheduler_state.active - 1);
		}
	}
}

/* php_io_can_yield() for the calling thread: only a thread that has a scheduler can give way.
 * The provider is per thread (FG(io_hooks)), so a PHP thread that is not a request thread
 * (the threads of ext-parallel, helpers of other extensions) has none: its waits are the
 * core's own, and nothing is offloaded or switched to non-blocking IO on its behalf. */
static bool php_scheduler_can_yield(php_io_hooks *hooks)
{
	return php_scheduler_state.slots != NULL;
}

/* The wait of a request that is being torn down: it fails, with the unwind exception
 * of exit() pending (it runs destructors, skips finally blocks, and no catch of the
 * request can take it), as the IO provider contract wants a cancellation (php_io_hooks.h).
 * Every wait of the request fails like this, also one made after code swallowed the
 * exception: nothing of an aborted request waits for anyone any more. (The core fails a
 * wait made while an exception is pending by itself, without asking the provider.) Never
 * a bailout, which would skip the bookkeeping of whoever is in the middle of a wait. */
static zend_result php_scheduler_wait_cancelled(php_io_op_result *result)
{
	if (!EG(exception)) {
		zend_throw_unwind_exit();
	}
	result->status = PHP_IO_CANCELLED;
	result->res = -1;
	result->error = ECANCELED;
	return FAILURE;
}

/* What a wait asks for: the descriptors of its members and the first deadline of them. The
 * array lives on the stack of the request's fiber while it is parked. */
typedef struct {
	struct pollfd *fds;
	unsigned int nfds;
	/* the descriptor index of each member, or -1 for one that waits for time only */
	int *member_fd;
	uint64_t deadline_ns;
} php_scheduler_wait;

static short php_scheduler_poll_events(uint32_t events)
{
	return (short) (((events & (PHP_POLL_READ | PHP_POLL_PROCESS | PHP_POLL_SIGNAL)) ? POLLIN : 0)
			| ((events & PHP_POLL_WRITE) ? POLLOUT : 0)
			| ((events & PHP_POLL_PRI) ? POLLPRI : 0));
}

static uint32_t php_scheduler_revents(short revents)
{
	return ((revents & POLLIN) ? PHP_POLL_READ : 0)
			| ((revents & POLLOUT) ? PHP_POLL_WRITE : 0)
			| ((revents & POLLPRI) ? PHP_POLL_PRI : 0)
			| ((revents & (POLLERR | POLLNVAL)) ? PHP_POLL_ERROR : 0)
			| ((revents & POLLHUP) ? PHP_POLL_HUP : 0);
}

/* The readiness a wait for the operation is for (PHP_POLL_*), 0 for an operation that waits for
 * time only or that the scheduler does not wait for. A Read, Recv, Accept, Write, Send or
 * Connect gets here when its call found it would block: the wait is for the descriptor, and the
 * core tries the call again (Ready), as for a Poll. */
static uint32_t php_scheduler_op_events(const php_io_op *op)
{
	switch (op->type) {
		case PHP_IO_OP_POLL:
			return op->u.poll.events;
		case PHP_IO_OP_READ:
		case PHP_IO_OP_RECV:
		case PHP_IO_OP_ACCEPT:
		case PHP_IO_OP_WAITPID:
		case PHP_IO_OP_SIGWAIT:
			return PHP_POLL_READ;
		case PHP_IO_OP_WRITE:
		case PHP_IO_OP_SEND:
			return PHP_POLL_WRITE;
		case PHP_IO_OP_CONNECT:
			/* a connect that was not started is the core's to start */
			return (op->flags & PHP_IO_OP_F_CONNECT_STARTED) ? PHP_POLL_WRITE : 0;
		default:
			return 0;
	}
}

/* The milliseconds a deadline has left, rounded up; -1: for ever, 0: none (a non-blocking
 * deadline or one that has passed) */
static int php_scheduler_deadline_ms(const php_deadline *deadline)
{
	php_deadline copy = *deadline;
	const php_deadline *dl = &copy;

	if (php_deadline_is_infinite(&copy)) {
		return -1;
	}
	if (dl->hrtime == 0) {
		return 0;
	}
	zend_hrtime_t ns = php_io_deadline_remaining(&copy, zend_hrtime());
	zend_hrtime_t ms = (ns + 999999) / 1000000;

	return ms > INT_MAX ? INT_MAX : (int) ms;
}

/* The members of an Any: false when one is not something the scheduler waits for (a Poll
 * without a usable descriptor, or an operation of another kind), and the core then runs the
 * Any as a whole. */
static bool php_scheduler_any_members(const php_io_op *op)
{
	for (uint32_t i = 0; i < op->u.any.n; i++) {
		const php_io_op *m = op->u.any.ops[i];

		if (m->type == PHP_IO_OP_TIMER) {
			continue;
		}
		if (m->type != PHP_IO_OP_POLL || m->fd == SOCK_ERR || !php_scheduler_poll_events(m->u.poll.events)) {
			return false;
		}
	}
	return true;
}

/* A name lookup, on a helper thread while the request waits for it (php_offload_run(), which
 * parks the request through this provider). The arguments are the caller's and stay valid for
 * the call; the thread uses them only through the libc calls. */
typedef struct {
	php_io_op *op;
	int ret;
} php_scheduler_lookup_job;

static void php_scheduler_lookup_run(void *arg)
{
	php_scheduler_lookup_job *job = arg;
	php_io_op *op = job->op;

	if (op->type == PHP_IO_OP_GETADDRINFO) {
		job->ret = getaddrinfo(op->u.getaddrinfo.node, op->u.getaddrinfo.service,
				op->u.getaddrinfo.hints, op->u.getaddrinfo.res);
	} else {
		job->ret = getnameinfo(op->u.getnameinfo.addr, op->u.getnameinfo.addrlen,
				op->u.getnameinfo.host, op->u.getnameinfo.hostlen,
				op->u.getnameinfo.service, op->u.getnameinfo.servicelen, op->u.getnameinfo.flags);
	}
}

static zend_result php_scheduler_lookup(php_io_op *op, php_io_op_result *result)
{
	php_scheduler_lookup_job job = { .op = op, .ret = EAI_FAIL };

	if (!php_offload_run(php_scheduler_lookup_run, &job)) {
		/* the request is being torn down: the unwind exception is pending */
		return php_scheduler_wait_cancelled(result);
	}
	result->status = PHP_IO_DONE;
	result->res = job.ret == 0 ? 0 : -1;
	result->error = job.ret;
	return SUCCESS;
}

/* The provider's run(): suspends the running request while the operation waits, instead
 * of blocking the thread. In a thread without a request in flight (the scheduler's own
 * main context, finish()), and where a fiber switch is not allowed, it answers Unsupported
 * and the core waits itself, blocking, as without a provider. A Poll, a Timer, an Any of them,
 * a WaitPid and a SigWait park the request; so does a Read, Write, Recv, Send, Accept or
 * Connect that found it would block (the answer is Ready, and the core tries the call again).
 * Name lookups run on a helper thread. The rest (fsync, files) is answered Unsupported, and the
 * core does it. */
static zend_result php_scheduler_io_run(php_io_hooks *hooks, php_io_op *op, php_io_op_result *result)
{
	php_scheduler_slot *slot = php_scheduler_state.current;
	zend_fiber_transfer transfer = {0};

	result->index = 0;
	result->res = 0;
	result->error = 0;

	/* which operations wait for readiness or time */
	php_io_op *single[1] = { op };
	php_io_op **members = single;
	uint32_t n_members = 1;
	bool is_any = op->type == PHP_IO_OP_ANY;

	switch (op->type) {
		case PHP_IO_OP_POLL:
		case PHP_IO_OP_READ:
		case PHP_IO_OP_RECV:
		case PHP_IO_OP_ACCEPT:
		case PHP_IO_OP_WRITE:
		case PHP_IO_OP_SEND:
		case PHP_IO_OP_CONNECT:
		case PHP_IO_OP_WAITPID:
		case PHP_IO_OP_SIGWAIT:
			if (op->fd == SOCK_ERR || !php_scheduler_poll_events(php_scheduler_op_events(op))) {
				result->status = PHP_IO_UNSUPPORTED;
				return SUCCESS;
			}
			break;
		case PHP_IO_OP_TIMER:
			break;
		case PHP_IO_OP_GETADDRINFO:
		case PHP_IO_OP_GETNAMEINFO:
			/* a lookup that can take the resolver's whole timeout runs on a helper thread,
			 * where this request can be set aside for it */
			break;
		case PHP_IO_OP_ANY:
			if (!php_scheduler_any_members(op)) {
				result->status = PHP_IO_UNSUPPORTED;
				return SUCCESS;
			}
			members = op->u.any.ops;
			n_members = op->u.any.n;
			break;
		default:
			result->status = PHP_IO_UNSUPPORTED;
			return SUCCESS;
	}

	if (!slot && php_scheduler_state.finishing && op->type == PHP_IO_OP_POLL
			&& op->u.poll.events == PHP_POLL_WRITE) {
		/* the rest of a response of a request that could not send it from its fiber
		 * (an error ended it) and that the client does not take: the others are not
		 * held up for it, the connection is dropped. A failure, not a timeout: a
		 * caller that is told it timed out before its deadline has passed waits again,
		 * which here would spin until it had. */
		result->status = PHP_IO_DONE;
		result->res = -1;
		result->error = ETIMEDOUT;
		return SUCCESS;
	}

	if (slot && slot->aborting) {
		/* The request is being torn down, and gets here again from a destructor, a
		 * shutdown function, an output handler or code that ignores the failure; a
		 * real poll would hold up every other request for as long as it takes. Fail
		 * the same way on each wait instead. */
		return php_scheduler_wait_cancelled(result);
	}

	if (!slot || zend_fiber_switch_blocked()) {
		if (slot && !slot->blocked_logged) {
			/* the one place where a request that could give way does not: say why, once */
			slot->blocked_logged = true;
			if (php_scheduler_state.ops->wait_not_yielding) {
				php_scheduler_state.ops->wait_not_yielding(slot->data);
			}
		}
		result->status = PHP_IO_UNSUPPORTED;
		return SUCCESS;
	}

	if (op->type == PHP_IO_OP_GETADDRINFO || op->type == PHP_IO_OP_GETNAMEINFO) {
		return php_scheduler_lookup(op, result);
	}

	/* the descriptors, one for each member that has one (a WaitPid or a SigWait has the one
	 * of the op) */
	struct pollfd stack_fds[8];
	int stack_member_fd[8];
	struct pollfd *fds = n_members <= 8 ? stack_fds : safe_emalloc(n_members, sizeof(*fds), 0);
	int *member_fd = n_members <= 8 ? stack_member_fd : safe_emalloc(n_members, sizeof(int), 0);
	unsigned int nfds = 0;

	for (uint32_t i = 0; i < n_members; i++) {
		const php_io_op *m = members[i];

		member_fd[i] = -1;
		if (m->type != PHP_IO_OP_TIMER) {
			uint32_t events = php_scheduler_op_events(m);

			fds[nfds].fd = m->fd;
			fds[nfds].events = php_scheduler_poll_events(events);
			fds[nfds].revents = 0;
			member_fd[i] = (int) nfds++;
		}
	}

	int ready;

	for (;;) {
		/* the first of the deadlines of the members, now */
		int timeout_ms = -1;

		for (uint32_t i = 0; i < n_members; i++) {
			int ms = php_scheduler_deadline_ms(&members[i]->deadline);

			if (ms >= 0 && (timeout_ms < 0 || ms < timeout_ms)) {
				timeout_ms = ms;
			}
		}

		if (timeout_ms == 0) {
			/* a non-blocking op, or a deadline that has passed: one look, and the
			 * provider answers */
			ready = nfds ? php_poll2((php_pollfd *) fds, nfds, 0) : 0;
			break;
		}

		php_scheduler_check_blocking(slot);

		slot->fds = fds;
		slot->nfds = nfds;
		slot->deadline = timeout_ms < 0 ? 0 : php_scheduler_now_ms() + timeout_ms;
		slot->fiber_resume = EG(current_fiber_context);

		transfer.context = slot->fiber_caller;
		ZVAL_NULL(&transfer.value);
		zend_fiber_switch_context(&transfer);

		slot->fds = NULL;
		slot->nfds = 0;
		slot->deadline = 0;

		if (slot->aborting) {
			if (fds != stack_fds) {
				efree(fds);
				efree(member_fd);
			}
			return php_scheduler_wait_cancelled(result);
		}
		ready = slot->wait_result;
		if (ready != 0) {
			break;
		}
		/* nothing is ready: the deadline has passed, or the wakeup was early. The deadlines
		 * are looked at again, and a wait that has time left parks again. */
	}

	if (ready < 0) {
		/* poll() failed for the descriptors of this wait (EBADF and the like) */
		result->status = PHP_IO_DONE;
		result->res = -1;
		result->error = errno ? errno : EIO;
	} else if (is_any) {
		uint32_t n_results = 0;

		for (uint32_t i = 0; i < n_members; i++) {
			const php_io_op *m = members[i];
			php_io_op_result *r = &op->u.any.results[n_results];

			if (m->type == PHP_IO_OP_TIMER) {
				if (php_scheduler_deadline_ms(&m->deadline) == 0) {
					r->status = PHP_IO_DONE;
					r->index = i;
					r->res = 0;
					r->error = 0;
					n_results++;
				}
			} else if (fds[member_fd[i]].revents) {
				r->status = PHP_IO_DONE;
				r->index = i;
				r->res = php_scheduler_revents(fds[member_fd[i]].revents);
				r->error = 0;
				n_results++;
			}
		}
		op->u.any.n_results = n_results;
		result->status = PHP_IO_DONE;
	} else if (op->type == PHP_IO_OP_TIMER) {
		result->status = PHP_IO_DONE;
	} else if (ready == 0) {
		result->status = PHP_IO_TIMEOUT;
	} else {
		result->status = op->type == PHP_IO_OP_POLL ? PHP_IO_DONE : PHP_IO_READY;
		result->res = php_scheduler_revents(fds[0].revents);
	}

	if (fds != stack_fds) {
		efree(fds);
		efree(member_fd);
	}
	return SUCCESS;
}

static void php_scheduler_dtor(php_io_hooks *hooks)
{
	/* nothing of the scheduler's own is tied to the provider record */
}

static const php_io_hooks_ext_ops php_scheduler_ext_ops = {
	.base = { .run = php_scheduler_io_run, .add = NULL, .remove = NULL, .dtor = php_scheduler_dtor },
	.can_yield = php_scheduler_can_yield,
	.owner = "php_scheduler",
	.ext_flags = 0,
};

static ZEND_STACK_ALIGNED void php_scheduler_execute(zend_fiber_transfer *transfer)
{
	php_scheduler_slot *slot = php_scheduler_state.current;
	zend_execute_data frame;

	EG(vm_stack) = NULL;

	zend_first_try {
		zend_vm_stack stack = zend_vm_stack_new_page(PHP_SCHEDULER_VM_STACK_PAGE_SIZE, NULL);
		zval retval;

		EG(vm_stack) = stack;
		EG(vm_stack_top) = stack->top;
		EG(vm_stack_end) = stack->end;
		EG(vm_stack_page_size) = PHP_SCHEDULER_VM_STACK_PAGE_SIZE;

		memset(&frame, 0, sizeof(frame));
		php_scheduler_frame.common.function_name = (zend_string *) &php_scheduler_frame_name;
		frame.func = &php_scheduler_frame;
		EG(current_execute_data) = &frame;
		EG(active_fiber) = NULL;
		EG(jit_trace_num) = 0;
#ifdef ZEND_CHECK_STACK_LIMIT
		EG(stack_base) = zend_fiber_stack_base(slot->fiber.stack);
		EG(stack_limit) = zend_fiber_stack_limit(slot->fiber.stack);
#endif

		if (php_scheduler_state.ops->read_request(slot->data)) {
			ZVAL_UNDEF(&retval);
			zend_call_known_fcc(&slot->fcc, &retval, 0, NULL, NULL);
			zval_ptr_dtor(&retval);

			if (php_worker_ran_out_of_memory()) {
				zend_bailout();
			}

			zend_object *exception = php_worker_take_exception();
			if (exception) {
				zend_exception_error(exception, E_ERROR);
				zend_bailout();
			}

			/* The response is sent here, in the request's own fiber, while it can still
			 * give way: a client that does not read a large response then holds only
			 * itself. Nothing unwinds in there: a fatal error or a timeout in a shutdown
			 * function or an output handler comes back as FAILURE, and the application
			 * is then left half way through something, as after any other bailout.
			 *
			 * A request that was aborted got here through the unwind exception of its
			 * failed wait (taken above, as for exit()): its shutdown functions still
			 * run, but every wait in them fails at once. What it writes, and what its
			 * output handlers pass on (also the one it was waiting in), is dropped
			 * (php_output_set_abandoned(), see php_scheduler_unwind()), as when the abort was a
			 * bailout, and it is a bailed request, whose response is not sent from
			 * here. */
			if (php_worker_request_complete() == FAILURE || slot->aborting) {
				slot->bailed = true;
			} else if (php_scheduler_state.ops->response_end) {
				/* the last block and the end of the response: finish() cannot wait for a
				 * client whose socket buffer is full, and would lose them */
				php_scheduler_state.ops->response_end(slot->data);
			}
		}
	} zend_catch {
		slot->bailed = true;
	} zend_end_try();

	if (EG(vm_stack)) {
		zend_vm_stack_destroy();
	}

	slot->done = true;
	transfer->context = slot->fiber_caller;
	ZVAL_NULL(&transfer->value);
	transfer->flags = 0;
}

/* Moves the state of the running request into its slot, and leaves the thread
 * in the state between two requests */
static void php_scheduler_suspend(php_scheduler_slot *slot)
{
	if (php_scheduler_state.ops->suspend) {
		php_scheduler_state.ops->suspend(slot->data);
	}

	php_request_context_suspend(slot->request_ctx);
}

static void php_scheduler_resume(php_scheduler_slot *slot)
{
	/* the thread leaves the state between two requests first (the SAPI's idle hooks) */
	php_request_context_resume(slot->request_ctx);

	if (php_scheduler_state.ops->resume) {
		php_scheduler_state.ops->resume(slot->data);
	}
}

/* Runs the request until it waits again or is done */
static void php_scheduler_switch_to(php_scheduler_slot *slot)
{
	zend_fiber_transfer transfer = {0};

	slot->fiber_caller = EG(current_fiber_context);
	php_scheduler_state.current = slot;

	/* every slice, whatever max_input_time is: the timer set while the request
	 * was read stopped when the request first gave way */
	{
		zend_long limit = zend_ini_long_literal("max_execution_time");

		if (limit > 0) {
			zend_long left = limit * 1000 - (zend_long) slot->executed;

			/* one more second at least, the timer has that resolution */
			zend_set_timeout(left > 0 ? (left + 999) / 1000 : 1, 0);
		}
	}

	uint64_t slice = php_scheduler_now_ms();
	slot->blocking_start = slice;

	transfer.context = slot->fiber_resume;
	ZVAL_NULL(&transfer.value);
	zend_fiber_switch_context(&transfer);

	slot->executed += php_scheduler_now_ms() - slice;
	zend_unset_timeout();
	php_scheduler_state.current = NULL;
}

static void php_scheduler_finish(php_scheduler_slot *slot)
{
	slot->active = false;
	php_scheduler_state.active--;
	zend_fcc_dtor(&slot->fcc);

	php_scheduler_state.finishing = true;
	zend_try {
		php_scheduler_state.ops->finish(slot->data, php_scheduler_state.active > 0);
	} zend_catch {
		/* the flag belongs to this call: the script goes on to wait for its own
		 * sockets after the bailout, and must not find it set */
		php_scheduler_state.finishing = false;
		php_output_set_abandoned(false);
		zend_bailout();
	} zend_end_try();
	php_scheduler_state.finishing = false;
	/* the request is over: its output layer is the thread's again */
	php_output_set_abandoned(false);
}

/* Switches to a request and deals with how it came back. Returns true once it
 * is over. */
static bool php_scheduler_run(php_scheduler_slot *slot)
{
	php_scheduler_switch_to(slot);

	if (!slot->done) {
		php_scheduler_suspend(slot);
		return false;
	}

	return true;
}

/* Unwinds a request that waits: it gets a response, then is finished */
static void php_scheduler_unwind(php_scheduler_slot *slot)
{
	slot->aborting = true;
	php_scheduler_resume(slot);
	/* what this request writes from now on is not sent, whichever handler it is in */
	php_output_set_abandoned(true);
	php_scheduler_switch_to(slot);
	/* every wait of an aborting request fails at once, so it cannot park again */
	ZEND_ASSERT(slot->done);
	/* what its output buffers still hold is dropped too; the response that follows is ours */
	php_output_discard_all();
	php_output_set_abandoned(false);
	if (!SG(headers_sent)) {
		SG(sapi_headers).http_response_code = 500;
	}
	php_scheduler_finish(slot);
}

/* request_terminate_timeout, for one request: the others keep going */
static void php_scheduler_expire(php_scheduler_slot *slot, int seconds)
{
	if (php_scheduler_state.ops->expired) {
		php_scheduler_state.ops->expired(slot->data, seconds);
	}

	php_scheduler_unwind(slot);
	/* it was stopped half way through whatever it did */
	php_scheduler_state.ops->script_unsafe();
}

/* The provider the scheduler installed is taken away when the script ends. It is the
 * thread's own (FG(io_hooks)), so this touches no other thread. Only what the scheduler
 * holds: a provider another owner installed since is not ours to remove. */
static void php_scheduler_uninstall_provider(void)
{
	if (php_io_hooks_current() == &php_scheduler_state.hooks) {
		php_io_hooks_ext_unregister();
	}
}

static void php_scheduler_unwind_all(void)
{
	for (int i = 0; i < php_scheduler_state.size; i++) {
		php_scheduler_slot *slot = &php_scheduler_state.slots[i];

		if (slot->active) {
			php_scheduler_unwind(slot);
		}
	}
}

PHPAPI void php_scheduler_abort(void)
{
	php_scheduler_unwind_all();
	php_scheduler_uninstall_provider();
}

static bool php_scheduler_start(php_scheduler_slot *slot, zend_fcall_info_cache *fcc)
{
	const php_scheduler_ops *ops = php_scheduler_state.ops;

	ops->bind(slot->data);

	if (zend_fiber_init_context(&slot->fiber, php_scheduler_execute, php_scheduler_execute, EG(fiber_stack_size)) == FAILURE) {
		/* no stack for another request: this one is told so, the rest go on */
		php_scheduler_state.finishing = true;
		zend_try {
			ops->bind_failed(slot->data);
		} zend_catch {
			php_scheduler_state.finishing = false;
			zend_bailout();
		} zend_end_try();
		php_scheduler_state.finishing = false;
		return false;
	}

	slot->active = true;
	if (ops->started) {
		ops->started(slot->data);
	}
	slot->started = php_scheduler_now_ms();
	slot->executed = 0;
	slot->done = slot->bailed = slot->aborting = slot->blocked_logged = false;
	slot->fds = NULL;
	slot->nfds = 0;
	slot->deadline = 0;
	slot->wait_result = 0;
	php_scheduler_state.active++;
	zend_fcc_dup(&slot->fcc, fcc);
	slot->fiber_resume = &slot->fiber;

	return true;
}

PHPAPI bool php_scheduler_init(const php_scheduler_ops *ops, int concurrency)
{
	ZEND_ASSERT(concurrency > 0);

	if (php_scheduler_state.slots) {
		return false;
	}

	php_scheduler_state.ops = ops;
	php_scheduler_state.size = concurrency;
	php_scheduler_state.slots = pecalloc(concurrency, sizeof(*php_scheduler_state.slots), 1);

	for (int i = 0; i < concurrency; i++) {
		php_scheduler_slot *slot = &php_scheduler_state.slots[i];

		slot->data = ops->slot_init(i);
		slot->request_ctx = php_request_context_create();
	}

	return true;
}

PHPAPI void php_scheduler_free(void)
{
	if (!php_scheduler_state.slots) {
		return;
	}

	ZEND_ASSERT(php_scheduler_state.active == 0);

	for (int i = 0; i < php_scheduler_state.size; i++) {
		php_scheduler_slot *slot = &php_scheduler_state.slots[i];

		if (slot->request_ctx) {
			php_request_context_destroy(slot->request_ctx);
		}
		if (php_scheduler_state.ops->slot_free) {
			php_scheduler_state.ops->slot_free(slot->data);
		}
	}

	pefree(php_scheduler_state.slots, 1);
	php_scheduler_state.slots = NULL;
	php_scheduler_state.size = 0;
}

/* A request completed in the main context: its slot is free again. A request
 * that bailed leaves the application half way through something, so the script is
 * not reused, but the requests that are running finish. */
static void php_scheduler_complete(php_scheduler_slot *slot)
{
	bool bailed = slot->bailed;

	php_scheduler_finish(slot);
	if (bailed) {
		php_scheduler_state.ops->script_unsafe();
	}
}

/* The scheduler waits for its requests through its IO provider, so it has to be the one
 * installed on this thread: it registers itself while its loop runs (and takes itself away
 * when the script ends). Another provider (an extension that forwards waits to its own
 * loop, a userland one) is not replaced: two owners would each suspend the same request
 * their own way. */
static bool php_scheduler_own_provider(void)
{
	if (php_io_hooks_current() == &php_scheduler_state.hooks) {
		return true;
	}
	if (php_io_hooks_current() != NULL) {
		return false;
	}
	php_scheduler_state.hooks.ops = &php_scheduler_ext_ops.base;
	php_scheduler_state.hooks.flags = 0;
	return php_io_hooks_ext_register(&php_scheduler_state.hooks, &php_scheduler_ext_ops) == SUCCESS;
}

/* The event loop. Returns true when a request was completed, false when the
 * script should end and nothing is in flight. */
PHPAPI bool php_scheduler_handle_request(zend_fcall_info_cache *fcc)
{
	const php_scheduler_ops *ops = php_scheduler_state.ops;
	struct pollfd *fds = NULL;
	size_t fds_size = 0;
	bool completed = false;
	int poll_failures = 0;
	int size = php_scheduler_state.size;
	php_scheduler_slot *slots = php_scheduler_state.slots;

	if (!php_scheduler_own_provider()) {
		zend_throw_error(NULL, "Requests cannot run side by side: the IO provider is owned by %s, not by the scheduler",
			php_io_hooks_owner() ? php_io_hooks_owner() : "another provider");
		return false;
	}

	while (!completed) {
		bool draining = ops->is_draining();
		size_t nfds = 0, needed = size + 1;
		uint64_t now = php_scheduler_now_ms();
		int timeout = PHP_SCHEDULER_POLL_INTERVAL_MS;

		/* connections accepted but not read yet are still owed an answer */
		if (draining && !php_scheduler_state.active && !(ops->has_pending && ops->has_pending())) {
			ops->drained();
			break;
		}

		for (int i = 0; i < size; i++) {
			needed += slots[i].active ? slots[i].nfds : 0;
		}
		if (needed > fds_size) {
			fds_size = needed * 2;
			fds = safe_erealloc(fds, fds_size, sizeof(*fds), 0);
		}

		/* what the suspended requests wait for */
		for (int i = 0; i < size; i++) {
			php_scheduler_slot *slot = &slots[i];

			if (!slot->active) {
				continue;
			}
			/* a request that is in flight has run and is suspended: it is started and run
			 * to its first wait in one go */
			ZEND_ASSERT(slot->fiber.status == ZEND_FIBER_STATUS_SUSPENDED);
			if (slot->nfds) {
				memcpy(&fds[nfds], slot->fds, slot->nfds * sizeof(*fds));
				nfds += slot->nfds;
			}
			if (slot->deadline) {
				int left = slot->deadline > now ? (int) (slot->deadline - now) : 0;
				timeout = MIN(timeout, left);
			}
		}

		/* and what new requests arrive on */
		size_t first_incoming = nfds;
		nfds += ops->poll_new(&fds[nfds], draining);

		if (php_poll2((php_pollfd *) fds, nfds, timeout) < 0 && errno != EINTR) {
			ops->poll_failed();
			if (++poll_failures >= PHP_SCHEDULER_POLL_FAILURES_MAX) {
				/* poll() does not recover, and without it no request can be resumed:
				 * answer them and give the thread back instead of spinning */
				bool in_flight = php_scheduler_state.active > 0;

				php_scheduler_unwind_all();
				if (in_flight) {
					ops->script_unsafe();
				}
				break;
			}
			continue;
		}
		poll_failures = 0;
		now = php_scheduler_now_ms();

		if (ops->tick) {
			ops->tick(now);
		}

		/* requests that ran past request_terminate_timeout */
		int terminate = ops->terminate_timeout ? ops->terminate_timeout() : 0;
		for (int i = 0; terminate > 0 && i < size; i++) {
			php_scheduler_slot *slot = &slots[i];

			if (slot->active && !slot->aborting
					&& now - slot->started >= (uint64_t) terminate * 1000) {
				/* the poll set no longer matches the slots */
				php_scheduler_expire(slot, terminate);
				goto next_iteration;
			}
		}

		/* continue the requests that can run */
		size_t at = 0;
		for (int i = 0; i < size && !completed; i++) {
			php_scheduler_slot *slot = &slots[i];
			int ready = 0;

			if (!slot->active) {
				continue;
			}
			for (unsigned int n = 0; n < slot->nfds; n++) {
				slot->fds[n].revents = fds[at + n].revents;
				ready += fds[at + n].revents != 0;
			}
			at += slot->nfds;

			if (!ready && (!slot->deadline || slot->deadline > now)) {
				continue;
			}

			slot->wait_result = ready;
			php_scheduler_resume(slot);
			if (php_scheduler_run(slot)) {
				php_scheduler_complete(slot);
				completed = true;
			}
		}

		if (completed) {
			break;
		}

		/* take one new request */
		for (size_t n = first_incoming; n < nfds; n++) {
			php_scheduler_slot *slot;

			if (!fds[n].revents) {
				continue;
			}
			slot = ops->accept(&fds[n]);
			if (!slot) {
				continue;
			}
			if (!php_scheduler_start(slot, fcc)) {
				continue;
			}
			if (php_scheduler_run(slot)) {
				php_scheduler_complete(slot);
				completed = true;
			}
			break;
		}
	next_iteration:;
	}

	if (fds) {
		efree(fds);
	}

	if (!completed) {
		php_scheduler_uninstall_provider();
	}

	return completed;
}

#endif /* PHP_WIN32 */
