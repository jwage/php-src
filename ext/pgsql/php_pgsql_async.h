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
 * libpq blocks inside PQexec() and friends. When PHP can run other requests
 * during a wait (php_io_can_yield(): an IO provider is installed that can park the
 * caller), the same calls are made with libpq's non-blocking interface and the waiting
 * is done through the IO hooks (php_io_poll(), php_io_sleep()); the calls of libpq that
 * can only block the thread (name lookups, PQcancel()) run on a helper thread
 * (php_offload_run()). Without such a provider every function here is the libpq call
 * it stands for, and nothing else.
 *
 * CANCELLATION. A wait the provider cuts short (the request is torn down) fails with
 * the unwind exception pending (php_io_failed_by_exception()). The functions here then
 * give up at once with their own failure value, leave the exception pending, raise no
 * message of their own and do not wait again; the connection is marked as cut (a
 * command that was not finished) so that whoever makes it idle resets it instead of
 * waiting for the server. The callers check EG(exception) before they report a
 * failure (pgsql_cancelled()).
 */
#ifndef PHP_PGSQL_ASYNC_H
#define PHP_PGSQL_ASYNC_H

#include "php_network.h"
#include "php_io_hooks.h"
#include "php_io_hooks_ext.h"
#include "php_offload.h"
#include "php_streams.h"
#include "zend_smart_str.h"
#include "zend_hrtime.h"
#include <libpq-fe.h>
#include <libpq-events.h>
#ifdef HAVE_LANGINFO_H
# include <langinfo.h>
#endif

/* A wait was cut short by the unwind exception of a cancelled request. Callers that
 * would report a failure with a warning check it first: the exception is the report. */
#define pgsql_cancelled() UNEXPECTED(EG(exception) != NULL)

/* A short sleep during which other requests run. False when it was cancelled. */
static inline bool pgsql_sleep_ms(int ms)
{
	return php_io_sleep(php_io_deadline_from_ms(ms), NULL) == SUCCESS;
}

/* php_io_poll() for a wait that a signal may interrupt: it is repeated then, with the same
 * (absolute) deadline. Returns the ready events, 0 on timeout (also a provider that woke
 * up early: see pgsql_wait_for()), -1 on error. -1 with errno ECANCELED and the unwind
 * exception pending is a cancelled wait. timeout_ms < 0 waits for ever. */
static inline int pgsql_wait(php_socket_t fd, uint32_t events, int timeout_ms)
{
	php_deadline dl;
	int ready;

	if (timeout_ms == 0) {
		php_deadline_init_nonblock(&dl);
	} else {
		dl = php_io_deadline_from_ms(timeout_ms);
	}
	while ((ready = php_io_poll(NULL, fd, events, &dl)) < 0 && errno == EINTR) {}
	return ready;
}

/* The same for a wait of a given length: a provider may return early with 0 (it has other
 * work to do), which is a wakeup and not the end of the wait. Returns the ready events, 0
 * when the time has passed, -1 on error. timeout_ms < 0 waits for ever. Where the caller
 * cannot yield it is the plain poll() it always was. */
static inline int pgsql_wait_for(php_socket_t fd, uint32_t events, int timeout_ms)
{
	if (!php_io_can_yield()) {
		int pollevents = (events & PHP_POLL_READ ? PHP_POLLREADABLE : 0) | (events & PHP_POLL_WRITE ? POLLOUT : 0);

		return php_pollfd_for_ms(fd, pollevents, timeout_ms);
	}

	php_deadline dl;

	if (timeout_ms == 0) {
		php_deadline_init_nonblock(&dl);
	} else {
		dl = php_io_deadline_from_ms(timeout_ms);
	}

	for (;;) {
		int ready;

		while ((ready = php_io_poll(NULL, fd, events, &dl)) < 0 && errno == EINTR) {}
		if (ready != 0 || timeout_ms == 0) {
			return ready;
		}
		if (!php_deadline_is_infinite(&dl) && php_io_deadline_remaining(&dl, zend_hrtime()) == 0) {
			return 0;
		}
	}
}

/* What the wrappers remember about a connection, in libpq's event instance data (an
 * event procedure that does nothing else gives libpq's connection a place for it).
 * It is made when it is first needed and freed with the connection.
 *  - owner: the fiber (the request, or a fiber inside it) that was running when the
 *    command the connection is running was sent
 *  - copy_nonblocking: the connection was put in non-blocking mode for a COPY, and
 *    goes back to blocking mode when the copy ends (not when the user's own code had
 *    it in non-blocking mode already)
 *  - cut: a command was cut short by a cancelled wait (a partly sent command, or
 *    results that were not read). The server may be waiting for the rest of the command, so
 *    a blocking read of the results could wait for ever: such a connection is reset or
 *    closed, never drained. pgsql_reset() clears it. */
typedef struct {
	void *owner;
	bool copy_nonblocking;
	bool cut;
} pgsql_conn_state;

static int pgsql_state_event(PGEventId id, void *info, void *pass_through)
{
	if (id == PGEVT_CONNDESTROY) {
		free(PQinstanceData(((PGEventConnDestroy *) info)->conn, pgsql_state_event));
	}
	return 1;
}

static inline pgsql_conn_state *pgsql_state(PGconn *conn, bool create)
{
	pgsql_conn_state *state = PQinstanceData(conn, pgsql_state_event);

	if (state || !create) {
		return state;
	}
	state = calloc(1, sizeof(*state));
	if (!state) {
		return NULL;
	}
	if (!PQregisterEventProc(conn, pgsql_state_event, "php", NULL)
			|| !PQsetInstanceData(conn, pgsql_state_event, state)) {
		free(state);
		return NULL;
	}
	return state;
}

/* Whether a command of the connection was cut short */
static inline bool pgsql_is_cut(PGconn *conn)
{
	pgsql_conn_state *state = pgsql_state(conn, false);

	return state && state->cut;
}

/* A wait was cancelled in the middle of a command */
static inline void pgsql_mark_cut(PGconn *conn)
{
	pgsql_conn_state *state = pgsql_state(conn, true);

	if (state) {
		state->cut = true;
	}
}

static inline void pgsql_set_owner(PGconn *conn)
{
	pgsql_conn_state *state = pgsql_state(conn, true);

	if (state) {
		state->owner = EG(current_fiber_context);
	}
}

/* The next result of a command sent with PQsend*(), or NULL when there are none (or
 * the wait was cancelled: pgsql_cancelled(); the connection is then cut).
 * If the wait itself fails (not a signal: that is repeated, and not a cancellation),
 * libpq's own blocking PQgetResult() takes over: the one case where this can wait
 * inside libpq, for a provider that is broken. */
static inline PGresult *pgsql_next_result(PGconn *conn)
{
	if (!php_io_can_yield()) {
		return PQgetResult(conn);
	}

	while (PQisBusy(conn)) {
		int events = pgsql_wait(PQsocket(conn), PHP_POLL_READ, 1000);

		if (php_io_failed_by_exception(events)) {
			pgsql_mark_cut(conn);
			return NULL;
		}
		if (events < 0 || !PQconsumeInput(conn)) {
			break;
		}
	}

	return PQgetResult(conn);
}

/* What PQexec() returns: the last result of a command that was sent. A request that
 * is torn down while it waits for the next one (the wait is cancelled) must not leave the
 * one it holds behind: NULL is returned then. */
static inline PGresult *pgsql_last_result(PGconn *conn)
{
	PGresult *last = NULL, *next;

	while ((next = pgsql_next_result(conn))) {
		PQclear(last);
		last = next;

		ExecStatusType status = PQresultStatus(next);
		if (status == PGRES_COPY_IN || status == PGRES_COPY_OUT || status == PGRES_COPY_BOTH) {
			break;
		}
	}
	if (pgsql_cancelled()) {
		PQclear(last);
		return NULL;
	}

	return last;
}

/* Reads and throws away the results of the commands that were sent. False when the
 * connection is in the middle of a COPY instead: PQgetResult() hands out the same
 * COPY result again and again for as long as the copy goes on, so a loop that waits
 * for NULL never ends (a request that is cut off in the middle of a COPY leaves its
 * connection like that). Such a connection can only be reset or closed. */
static inline bool pgsql_drain_results(PGconn *conn)
{
	PGresult *res;

	/* a command that was cut short is not read to its end: the server may wait for the rest of it */
	if (pgsql_is_cut(conn)) {
		return false;
	}

	while ((res = pgsql_next_result(conn))) {
		ExecStatusType status = PQresultStatus(res);

		PQclear(res);
		if (status == PGRES_COPY_IN || status == PGRES_COPY_OUT || status == PGRES_COPY_BOTH) {
			return false;
		}
	}

	return !pgsql_cancelled();
}

/* A connection runs one command at a time. PQTRANS_ACTIVE is libpq's own state
 * for "a command was sent and its results are not all read yet". When the command
 * was sent by this very fiber, what is left of it is thrown away, as PQexec() does
 * (PQexecStart()). While it belongs to another fiber, which shares the connection,
 * this waits for its turn instead of failing in libpq.
 *
 * This serializes commands, not transactions: two requests that share one
 * connection can still interleave statements between their commands, so a
 * connection must not be shared across concurrent requests when it carries a
 * transaction or session state (SET, search_path, prepared statements, advisory
 * locks). Persistent connections are never shared for that reason; only a
 * connection that user code keeps in a global of the worker script can be.
 * False when the wait was cancelled. */
static inline bool pgsql_wait_turn(PGconn *conn)
{
	if (PQtransactionStatus(conn) != PQTRANS_ACTIVE) {
		return true;
	}

	pgsql_conn_state *state = pgsql_state(conn, false);

	if (!state || !state->owner || state->owner == EG(current_fiber_context)) {
		pgsql_drain_results(conn);
		return !pgsql_cancelled();
	}

	/* bounded: whoever owns the connection may be gone, the command then fails instead of hanging */
	zend_hrtime_t deadline = zend_hrtime() + (zend_hrtime_t) 30 * 1000000000;

	while (PQtransactionStatus(conn) == PQTRANS_ACTIVE && zend_hrtime() < deadline) {
		if (!pgsql_sleep_ms(1)) {
			return false;
		}
	}
	return true;
}

/* PQflush() until everything is sent, in a connection that is in non-blocking
 * mode: 0 when done, -1 on error (also a cancelled wait: pgsql_cancelled(); what was
 * not sent stays in libpq's buffer and the connection is cut). With nothing to yield
 * to, it sleeps between attempts as before; otherwise it waits for the socket to take
 * more (and reads what the server sends meanwhile, as libpq's own blocking flush does). */
static inline int pgsql_flush(PGconn *conn)
{
	int ret;

	while ((ret = PQflush(conn)) == 1) {
		if (!php_io_can_yield()) {
			(void) pgsql_sleep_ms(10);
			continue;
		}

		int events = pgsql_wait(PQsocket(conn), PHP_POLL_WRITE | PHP_POLL_READ, 1000);

		if (php_io_failed_by_exception(events)) {
			pgsql_mark_cut(conn);
			return -1;
		}
		if (events < 0 || ((events & PHP_POLL_READ) && !PQconsumeInput(conn))) {
			return -1;
		}
	}

	return ret;
}

/* PQsendQuery() and its relatives wait inside libpq when the socket does not take
 * the whole command (a large query or parameter, a slow server), because the
 * connection is in blocking mode. They are called in non-blocking mode instead, and
 * the rest is sent while other requests run. begin returns what end needs. */
static inline int pgsql_send_begin(PGconn *conn)
{
	int was_nonblocking = PQisnonblocking(conn);

	if (!was_nonblocking) {
		PQsetnonblocking(conn, 1);
	}
	return was_nonblocking;
}

static inline int pgsql_send_end(PGconn *conn, int sent, int was_nonblocking)
{
	if (sent && pgsql_flush(conn) != 0) {
		sent = 0;
	}
	if (pgsql_cancelled()) {
		/* PQsetnonblocking(conn, 0) flushes what is left, and would block for it: the connection
		 * stays in non-blocking mode, it is cut and will be reset */
		return 0;
	}
	if (!was_nonblocking) {
		PQsetnonblocking(conn, 0);
	}
	if (sent) {
		pgsql_set_owner(conn);
	}
	return sent;
}

/* PQsendQuery(), waiting for the connection's turn, without blocking the process */
static inline int pgsql_send_query(PGconn *conn, const char *query)
{
	if (!php_io_can_yield()) {
		return PQsendQuery(conn, query);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendQuery(conn, query), was_nonblocking);
}

static inline int pgsql_send_query_params(PGconn *conn, const char *command, int nParams,
	const Oid *paramTypes, const char *const *paramValues, const int *paramLengths,
	const int *paramFormats, int resultFormat)
{
	if (!php_io_can_yield()) {
		return PQsendQueryParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn,
		PQsendQueryParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat),
		was_nonblocking);
}

static inline int pgsql_send_prepare(PGconn *conn, const char *name, const char *query,
	int nParams, const Oid *paramTypes)
{
	if (!php_io_can_yield()) {
		return PQsendPrepare(conn, name, query, nParams, paramTypes);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendPrepare(conn, name, query, nParams, paramTypes), was_nonblocking);
}

static inline int pgsql_send_query_prepared(PGconn *conn, const char *name, int nParams,
	const char *const *paramValues, const int *paramLengths, const int *paramFormats, int resultFormat)
{
	if (!php_io_can_yield()) {
		return PQsendQueryPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn,
		PQsendQueryPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat),
		was_nonblocking);
}

static inline PGresult *pgsql_exec(PGconn *conn, const char *query)
{
	if (!php_io_can_yield()) {
		return PQexec(conn, query);
	}

	return pgsql_send_query(conn, query) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_params(PGconn *conn, const char *command, int nParams,
	const Oid *paramTypes, const char *const *paramValues, const int *paramLengths,
	const int *paramFormats, int resultFormat)
{
	if (!php_io_can_yield()) {
		return PQexecParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat);
	}

	return pgsql_send_query_params(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_prepare(PGconn *conn, const char *name, const char *query,
	int nParams, const Oid *paramTypes)
{
	if (!php_io_can_yield()) {
		return PQprepare(conn, name, query, nParams, paramTypes);
	}

	return pgsql_send_prepare(conn, name, query, nParams, paramTypes) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_prepared(PGconn *conn, const char *name, int nParams,
	const char *const *paramValues, const int *paramLengths, const int *paramFormats, int resultFormat)
{
	if (!php_io_can_yield()) {
		return PQexecPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat);
	}

	return pgsql_send_query_prepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

#ifdef LIBPQ_HAS_CLOSE_PREPARED
/* PQclosePrepared() and PQclosePortal() */
static inline PGresult *pgsql_close_prepared(PGconn *conn, const char *name)
{
	if (!php_io_can_yield()) {
		return PQclosePrepared(conn, name);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendClosePrepared(conn, name), was_nonblocking) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_close_portal(PGconn *conn, const char *name)
{
	if (!php_io_can_yield()) {
		return PQclosePortal(conn, name);
	}

	if (!pgsql_wait_turn(conn)) {
		return 0;
	}
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendClosePortal(conn, name), was_nonblocking) ? pgsql_last_result(conn) : NULL;
}
#endif

/* Connecting.
 *
 * libpq's PQconnectStart() and PQconnectPoll() are "non-blocking" only as far as
 * the socket goes: the host name is looked up inside them (getaddrinfo(), which
 * blocks the thread for as long as the resolver takes, also for the next host of a
 * list), the user name may come from the name service, files are read (service
 * file, password file, certificates), and GSS negotiation talks to a KDC. Each
 * call therefore runs on a helper thread (php_offload_run()) while the request
 * waits, and the socket is waited for through the IO hooks (php_io_poll()). The
 * connection is not used by anything else until it is connected, so the thread owns
 * it for the length of one call. A cancelled wait (php_offload_run() returns false, or
 * the poll fails with the unwind exception) ends the attempt at once: the status is
 * never OK, and the callers close what they hold. */
typedef struct {
	PGconn *conn;
	PostgresPollingStatusType status;
	int result;
	int op;
} pgsql_connect_job;

enum { PGSQL_JOB_POLL, PGSQL_JOB_RESET_START, PGSQL_JOB_RESET_POLL
#ifdef LIBPQ_HAS_ASYNC_CANCEL
	, PGSQL_JOB_CANCEL_START, PGSQL_JOB_CANCEL_POLL
#endif
};

/* plain C, runs on a helper thread */
static void pgsql_connect_job_run(void *arg)
{
	pgsql_connect_job *job = arg;

	switch (job->op) {
		case PGSQL_JOB_POLL:
			job->status = PQconnectPoll(job->conn);
			break;
		case PGSQL_JOB_RESET_START:
			job->result = PQresetStart(job->conn);
			break;
		case PGSQL_JOB_RESET_POLL:
			job->status = PQresetPoll(job->conn);
			break;
#ifdef LIBPQ_HAS_ASYNC_CANCEL
		case PGSQL_JOB_CANCEL_START:
			job->result = PQcancelStart((PGcancelConn *) job->conn);
			break;
		case PGSQL_JOB_CANCEL_POLL:
			job->status = PQcancelPoll((PGcancelConn *) job->conn);
			break;
#endif
	}
}

/* False when the wait was cancelled (the job's result is not to be read) */
static inline bool pgsql_connect_job_do(pgsql_connect_job *job)
{
	if (!php_io_can_yield()) {
		pgsql_connect_job_run(job);
		return true;
	}

	return php_offload_run(pgsql_connect_job_run, job);
}

/* PQconnectStart() is where a long name lookup happens, and the connection does not
 * exist yet: nothing the caller owns is at stake, so the job works on a copy of the
 * connection string and the connection it makes, and a request that is torn down
 * meanwhile does not wait for the lookup (php_offload_run_copy()). The connection
 * belongs to the job until the caller has taken it: the abandon hook finishes it
 * when no one will (the request was cancelled while the thread was still busy, or the
 * result was never taken; a job no thread took has no connection). Returns NULL
 * for a cancelled wait (pgsql_cancelled()), and for libpq's out of memory. */
typedef struct {
	PGconn *conn;
	char conninfo[1];
} pgsql_connect_start_job;

/* plain C */
static void pgsql_connect_start_run(void *arg)
{
	pgsql_connect_start_job *job = arg;

	job->conn = PQconnectStart(job->conninfo);
}

static void pgsql_connect_start_abandon(void *arg)
{
	pgsql_connect_start_job *job = arg;

	if (job->conn) {
		PQfinish(job->conn);
	}
}

static inline PGconn *pgsql_connect_start(const char *conninfo)
{
	if (!php_io_can_yield()) {
		return PQconnectStart(conninfo);
	}

	size_t size = offsetof(pgsql_connect_start_job, conninfo) + strlen(conninfo) + 1;
	pgsql_connect_start_job *job = emalloc(size);

	job->conn = NULL;
	memcpy(job->conninfo, conninfo, strlen(conninfo) + 1);
	bool done = php_offload_run_copy(pgsql_connect_start_run, job, size, pgsql_connect_start_abandon);
	/* cancelled: the copy is the abandon hook's, "job" holds what the caller put in */
	PGconn *conn = done ? job->conn : NULL;

	efree(job);
	return conn;
}

/* PQconnectPoll(). A cancelled wait is PGRES_POLLING_FAILED (with the exception pending) */
static inline PostgresPollingStatusType pgsql_connect_poll(PGconn *conn)
{
	pgsql_connect_job job = {.conn = conn, .op = PGSQL_JOB_POLL};

	if (!pgsql_connect_job_do(&job)) {
		return PGRES_POLLING_FAILED;
	}
	return job.status;
}

/* How long a connection attempt may take, in milliseconds: the connect_timeout of
 * the connection string (libpq never raises the wait of 2 seconds or less, which
 * is its own rule), times the number of hosts, as libpq restarts the timeout for
 * each host. 0 when there is none: libpq's own attempt does not end by itself
 * then either (the system's TCP timeouts apply), and a request that must not wait
 * for ever has the timeout of the SAPI (the handler leaves a wait of a request
 * that is torn down). */
static inline int64_t pgsql_connect_timeout_ms(PGconn *conn)
{
	zend_long timeout = 0;
	int hosts = 1;
	PQconninfoOption *options = PQconninfo(conn);

	if (options) {
		for (PQconninfoOption *o = options; o->keyword; o++) {
			if (!o->val) {
				continue;
			}
			if (strcmp(o->keyword, "connect_timeout") == 0) {
				timeout = ZEND_STRTOL(o->val, NULL, 10);
			} else if (strcmp(o->keyword, "host") == 0 || strcmp(o->keyword, "hostaddr") == 0) {
				int n = 1;

				for (const char *p = o->val; *p; p++) {
					n += *p == ',';
				}
				hosts = MAX(hosts, n);
			}
		}
		PQconninfoFree(options);
	}

	if (timeout <= 0) {
		return 0;
	}
	/* a value in seconds that fits in 64 bits of nanoseconds, however large it is */
	return (int64_t) MIN(MAX(timeout, 2), 1000000) * 1000 * hosts;
}

/* What PQerrorMessage() says about a connection that did not connect, followed by
 * the reason that pgsql_connect() gave when it was our own deadline that ended the
 * attempt (libpq's message is then only the start of one: it names the server). */
static inline zend_string *pgsql_connect_error(PGconn *conn, const char *reason)
{
	smart_str message = {0};

	smart_str_appends(&message, PQerrorMessage(conn));
	if (reason) {
		smart_str_appends(&message, reason);
	}
	smart_str_0(&message);

	return message.s ? message.s : ZSTR_EMPTY_ALLOC();
}

/* The socket of what a job connects: a connection, or a cancel connection */
static inline php_socket_t pgsql_job_socket(const pgsql_connect_job *job)
{
#ifdef LIBPQ_HAS_ASYNC_CANCEL
	if (job->op == PGSQL_JOB_CANCEL_POLL) {
		return PQcancelSocket((PGcancelConn *) job->conn);
	}
#endif
	return PQsocket(job->conn);
}

/* Drives what was started (PQconnectStart(), PQresetStart(), PQcancelStart()) with
 * the polling function of the op: true when it is connected. False when libpq has
 * failed it (the status is BAD and libpq has a message), or when the attempt ran out
 * of time, or the wait for the socket failed: the status is then still that of a
 * connection in the middle of its handshake, never OK, and the caller treats
 * anything but OK as a failure.
 *
 * The time is measured, not counted: a provider may return early (0), and a wait
 * that is interrupted by a signal is repeated. A cancelled wait ends the attempt
 * at once with no reason (pgsql_cancelled() is true): not a timeout, no message.
 * timeout_ms is 0 for no deadline.
 * *reason (if reason is not NULL) says why the attempt was given up when libpq did
 * not fail it itself. */
static inline bool pgsql_connect_drive(PGconn *handle, int poll_op, int64_t timeout_ms, const char **reason)
{
	const char *unused;

	if (!reason) {
		reason = &unused;
	}
	*reason = NULL;

	pgsql_connect_job job = {.conn = handle, .op = poll_op, .status = PGRES_POLLING_WRITING};
	zend_hrtime_t deadline = timeout_ms > 0 ? zend_hrtime() + (zend_hrtime_t) timeout_ms * 1000000 : 0;

	while (job.status != PGRES_POLLING_OK && job.status != PGRES_POLLING_FAILED) {
		int wait_ms = -1;

		if (deadline) {
			zend_hrtime_t now = zend_hrtime();

			if (now >= deadline) {
				*reason = "timeout expired";
				return false;
			}
			wait_ms = (int) MIN((deadline - now + 999999) / 1000000, INT_MAX);
		}

		php_socket_t fd = pgsql_job_socket(&job);

		if (fd >= 0 && job.status != PGRES_POLLING_ACTIVE) {
			int ready = pgsql_wait(fd, job.status == PGRES_POLLING_READING ? PHP_POLL_READ : PHP_POLL_WRITE, wait_ms);

			if (php_io_failed_by_exception(ready)) {
				return false;
			}
			if (ready < 0) {
				*reason = "could not wait for the server";
				return false;
			}
			if (ready <= 0) {
				/* timed out, interrupted, or woken up early: the deadline decides */
				continue;
			}
		}

		if (!pgsql_connect_job_do(&job)) {
			return false;
		}
	}

	return job.status == PGRES_POLLING_OK;
}

static inline bool pgsql_connect_finish(PGconn *conn, bool reset, const char **reason)
{
	return pgsql_connect_drive(conn, reset ? PGSQL_JOB_RESET_POLL : PGSQL_JOB_POLL, pgsql_connect_timeout_ms(conn), reason);
}

/* PQconnectdb(): a connection that is not OK has failed. *reason is set when
 * the attempt was given up by us rather than failed by libpq (see
 * pgsql_connect_error()). NULL when the wait was cancelled (pgsql_cancelled()):
 * the connection is closed, whoever called checks before it reports a failure. */
static inline PGconn *pgsql_connect(const char *conninfo, const char **reason)
{
	*reason = NULL;
	if (!php_io_can_yield()) {
		return PQconnectdb(conninfo);
	}

	PGconn *conn = pgsql_connect_start(conninfo);

	if (!conn || PQstatus(conn) == CONNECTION_BAD) {
		return conn;
	}

	pgsql_connect_finish(conn, false, reason);
	if (pgsql_cancelled()) {
		/* a request that is torn down in the middle of the handshake owns the connection */
		PQfinish(conn);
		return NULL;
	}

	return conn;
}

/* PQreset() */
static inline void pgsql_reset(PGconn *conn)
{
	if (!php_io_can_yield()) {
		PQreset(conn);
		return;
	}

	pgsql_connect_job job = {.conn = conn, .op = PGSQL_JOB_RESET_START};

	if (!pgsql_connect_job_do(&job)) {
		return;
	}

	/* the old connection is gone, and with it what was left of the command */
	pgsql_conn_state *state = pgsql_state(conn, false);

	if (state) {
		state->cut = false;
		state->owner = NULL;
	}
	if (job.result) {
		pgsql_connect_finish(conn, true, NULL);
	}
}

/* A connection that is kept (a persistent one) is made ready for the next request:
 * what is left of its commands is read and thrown away. A connection in the middle
 * of a COPY can not be drained at all (it gets a new connection instead of the loop
 * that never ended). Where requests run side by side, a request that was cut off
 * (it timed out, or died) in the middle of a command must not wait for the server to
 * finish it either, and gets a new connection too: without a handler it is drained
 * as it always was. */
static inline void pgsql_make_idle(PGconn *conn, bool cut_off)
{
	if ((cut_off && php_io_can_yield() && PQtransactionStatus(conn) == PQTRANS_ACTIVE)
			|| pgsql_is_cut(conn) || !pgsql_drain_results(conn)) {
		pgsql_reset(conn);
	}
}

/* PQcancel() on the connection's query: 1 when the request was sent, otherwise 0
 * with a message in errbuf. It connects to the server (a name lookup, a connect,
 * and then waits until the server has dealt with the request), none of which has
 * a timeout of its own. libpq 17 has a cancel connection that works like any other
 * connection, and is driven like one. Before that PQcancel() runs on a helper
 * thread, which it may keep for as long as the network takes: it only works on the
 * cancel data it is given, not on the connection. */
#ifdef LIBPQ_HAS_ASYNC_CANCEL
static inline int pgsql_cancel(PGconn *conn, char *errbuf, int errbufsize)
{
	if (!php_io_can_yield()) {
		PGcancel *cancel = PQgetCancel(conn);
		int ret = PQcancel(cancel, errbuf, errbufsize);

		PQfreeCancel(cancel);
		return ret;
	}

	PGcancelConn *cancel = PQcancelCreate(conn);
	pgsql_connect_job job = {.conn = (PGconn *) cancel, .op = PGSQL_JOB_CANCEL_START};
	const char *reason = NULL;

	if (pgsql_connect_job_do(&job) && job.result) {
		pgsql_connect_drive((PGconn *) cancel, PGSQL_JOB_CANCEL_POLL, pgsql_connect_timeout_ms(conn), &reason);
	}
	if (pgsql_cancelled()) {
		/* a request that is torn down while it waits owns the cancel connection */
		PQcancelFinish(cancel);
		if (errbufsize > 0) {
			errbuf[0] = '\0';
		}
		return 0;
	}

	int ok = PQcancelStatus(cancel) == CONNECTION_OK;

	if (!ok) {
		snprintf(errbuf, errbufsize, "%s%s", PQcancelErrorMessage(cancel), reason ? reason : "");
	}
	PQcancelFinish(cancel);
	return ok;
}
#else
typedef struct {
	PGcancel *cancel;
	char *errbuf;
	int errbufsize;
	int result;
} pgsql_cancel_job;

static void pgsql_cancel_job_run(void *arg)
{
	pgsql_cancel_job *job = arg;

	job->result = PQcancel(job->cancel, job->errbuf, job->errbufsize);
}

static inline int pgsql_cancel(PGconn *conn, char *errbuf, int errbufsize)
{
	pgsql_cancel_job job = {.cancel = PQgetCancel(conn), .errbuf = errbuf, .errbufsize = errbufsize};
	bool done = php_offload_run(pgsql_cancel_job_run, &job);

	/* the job is on this stack: a cancelled wait has waited for the thread too */
	PQfreeCancel(job.cancel);
	if (!done) {
		if (errbufsize > 0) {
			errbuf[0] = '\0';
		}
		return 0;
	}
	return job.result;
}
#endif

/* PQsetClientEncoding() sends a query and waits for its answer. The answer to SET
 * changes the encoding libpq escapes in as well, so the command is sent the same
 * way as any other. "auto" is worked out by libpq from the locale's character set
 * (which it does not offer to anyone else) before it sends that query: the same
 * name is worked out here, from the same place, so that "auto" is sent like any
 * other name. A character set that PostgreSQL does not know by that name (libpq
 * also keeps a table of the system's own spellings) is left to libpq, which waits
 * for its one round trip. */
static inline int pgsql_set_client_encoding(PGconn *conn, const char *encoding)
{
	if (!php_io_can_yield()) {
		return PQsetClientEncoding(conn, encoding);
	}

	if (strcasecmp(encoding, "auto") == 0) {
		int id = -1;
#ifdef HAVE_LANGINFO_H
		const char *codeset = nl_langinfo(CODESET);

		if (codeset && *codeset) {
			id = pg_char_to_encoding(codeset);
		}
#endif
		if (id < 0) {
			return PQsetClientEncoding(conn, encoding);
		}
		encoding = pg_encoding_to_char(id);
	}

	const char *values[1] = {encoding};
	PGresult *res = pgsql_exec_params(conn, "SELECT pg_catalog.set_config('client_encoding', $1, false)", 1, NULL, values, NULL, NULL, 0);
	int ret = res && PQresultStatus(res) == PGRES_TUPLES_OK ? 0 : -1;

	PQclear(res);
	return ret;
}

/* COPY.
 *
 * PQgetCopyData() with async 0 and PQputCopyData() in blocking mode wait inside
 * libpq for the server, and for the socket to take more. */
static inline int pgsql_get_copy_data(PGconn *conn, char **buffer)
{
	if (!php_io_can_yield()) {
		return PQgetCopyData(conn, buffer, 0);
	}

	for (;;) {
		int ret = PQgetCopyData(conn, buffer, 1);

		if (ret != 0) {
			return ret;
		}
		int events = pgsql_wait(PQsocket(conn), PHP_POLL_READ, 1000);

		if (php_io_failed_by_exception(events)) {
			pgsql_mark_cut(conn);
			return -2;
		}
		if (events < 0 || !PQconsumeInput(conn)) {
			return -2;
		}
	}
}

/* Waits until a flush of the connection's output has a chance to go on. -1 on an
 * error and on a cancelled wait (the connection is cut then). */
static inline int pgsql_wait_writable(PGconn *conn)
{
	int events = pgsql_wait(PQsocket(conn), PHP_POLL_WRITE | PHP_POLL_READ, 1000);

	if (php_io_failed_by_exception(events)) {
		pgsql_mark_cut(conn);
		return -1;
	}
	return events < 0 || ((events & PHP_POLL_READ) && !PQconsumeInput(conn)) ? -1 : 0;
}

/* PQputCopyData() queues the data and sends it in pieces of 8 kB as it goes. Called in
 * non-blocking mode it says 0 when it can not queue more yet, and the wait for that is
 * ours. What is still queued at the end of the copy goes out with PQputCopyEnd(). The
 * connection stays in non-blocking mode until then, so that rows are not sent one by one:
 * libpq's own calls (PQexec() and the like) do not mind. A connection that was in
 * non-blocking mode already stays in it. */
static inline int pgsql_put_copy_data(PGconn *conn, const char *buffer, int nbytes)
{
	if (!php_io_can_yield()) {
		return PQputCopyData(conn, buffer, nbytes);
	}

	int ret;

	if (!PQisnonblocking(conn)) {
		pgsql_conn_state *state = pgsql_state(conn, true);

		if (PQsetnonblocking(conn, 1) == 0 && state) {
			state->copy_nonblocking = true;
		}
	}
	while ((ret = PQputCopyData(conn, buffer, nbytes)) == 0) {
		if (pgsql_wait_writable(conn) < 0) {
			return -1;
		}
	}
	return ret;
}

static inline int pgsql_put_copy_end(PGconn *conn, const char *errormsg)
{
	if (!php_io_can_yield()) {
		return PQputCopyEnd(conn, errormsg);
	}

	int ret;
	pgsql_conn_state *state = pgsql_state(conn, true);
	bool was_nonblocking = PQisnonblocking(conn) && !(state && state->copy_nonblocking);

	PQsetnonblocking(conn, 1);
	while ((ret = PQputCopyEnd(conn, errormsg)) == 0) {
		if (pgsql_wait_writable(conn) < 0) {
			return -1;
		}
	}
	if (ret < 0 || pgsql_flush(conn) != 0) {
		/* the mode stays as it is: PQsetnonblocking() would wipe libpq's error message
		 * (what pg_last_error() says), and a command of the connection sets it right */
		return -1;
	}
	/* everything is sent: back to blocking mode, which libpq switches to only then,
	 * unless the connection was in non-blocking mode before the copy */
	if (!was_nonblocking) {
		PQsetnonblocking(conn, 0);
	}
	if (state) {
		state->copy_nonblocking = false;
	}
	return ret;
}

/* PQputline() */
static inline int pgsql_putline(PGconn *conn, const char *string)
{
	if (!php_io_can_yield()) {
		return PQputline(conn, string);
	}

	return pgsql_put_copy_data(conn, string, (int) strlen(string)) == 1 ? 0 : EOF;
}

/* PQendcopy(): 0 when the copy is over and the server has said so. */
static inline int pgsql_end_copy(PGconn *conn)
{
	if (!php_io_can_yield()) {
		return PQendcopy(conn);
	}

	/* a copy in ends with PQputCopyEnd(); a copy out ends when its rows are read
	 * (what PQendcopy() does, but it waits inside libpq for the rows to come) */
	if (pgsql_put_copy_end(conn, NULL) != 1) {
		char *row;
		int n;

		while ((n = pgsql_get_copy_data(conn, &row)) > 0) {
			PQfreemem(row);
		}
		if (n != -1) {
			return 1;
		}
	}

	PGresult *res = pgsql_last_result(conn);
	int ret = res && PQresultStatus(res) == PGRES_COMMAND_OK ? 0 : 1;

	PQclear(res);
	return ret;
}

/* Large objects.
 *
 * libpq's lo_*() functions call the server's lo_* functions with PQfn(), which has
 * no non-blocking form, and the first one on a connection looks the functions up
 * with a blocking query of its own. The same server functions can be called with
 * a query (binary parameters and results), which is what these do when other
 * requests can run meanwhile. */
#ifndef INV_WRITE /* libpq/libpq-fs.h, which not every user of this file includes */
# define INV_WRITE 0x00020000
# define INV_READ  0x00040000
#endif

#define PGSQL_OID_INT4  23
#define PGSQL_OID_INT8  20
#define PGSQL_OID_OID   26
#define PGSQL_OID_BYTEA 17

static inline void pgsql_put32(char *p, uint32_t v)
{
	p[0] = (char) (v >> 24);
	p[1] = (char) (v >> 16);
	p[2] = (char) (v >> 8);
	p[3] = (char) v;
}

static inline void pgsql_put64(char *p, uint64_t v)
{
	pgsql_put32(p, (uint32_t) (v >> 32));
	pgsql_put32(p + 4, (uint32_t) v);
}

/* the one binary value a large object function returned */
static inline PGresult *pgsql_lo_call(PGconn *conn, const char *function, int nparams, const Oid *types,
	const char *const *values, const int *lengths)
{
	char query[96];
	const int formats[3] = {1, 1, 1};

	snprintf(query, sizeof(query), "SELECT pg_catalog.%s(%s)", function,
		nparams == 1 ? "$1" : nparams == 2 ? "$1,$2" : "$1,$2,$3");

	PGresult *res = pgsql_exec_params(conn, query, nparams, types, values, lengths, formats, 1);

	if (!res || PQresultStatus(res) != PGRES_TUPLES_OK || PQntuples(res) != 1 || PQnfields(res) != 1
			|| PQgetisnull(res, 0, 0)) {
		PQclear(res);
		return NULL;
	}
	return res;
}

static inline int64_t pgsql_lo_number(PGconn *conn, const char *function, int nparams, const Oid *types,
	const char *const *values, const int *lengths, int64_t failure)
{
	PGresult *res = pgsql_lo_call(conn, function, nparams, types, values, lengths);
	int64_t ret = failure;

	if (res) {
		const unsigned char *p = (const unsigned char *) PQgetvalue(res, 0, 0);

		if (PQgetlength(res, 0, 0) == 4) {
			ret = (int32_t) (((uint32_t) p[0] << 24) | ((uint32_t) p[1] << 16) | ((uint32_t) p[2] << 8) | p[3]);
		} else if (PQgetlength(res, 0, 0) == 8) {
			ret = 0;
			for (int i = 0; i < 8; i++) {
				ret = (int64_t) (((uint64_t) ret << 8) | p[i]);
			}
		}
		PQclear(res);
	}
	return ret;
}

static inline Oid pgsql_lo_creat(PGconn *conn, int mode)
{
	if (!php_io_can_yield()) {
		return lo_creat(conn, mode);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_INT4};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, (uint32_t) mode);
	return (Oid) pgsql_lo_number(conn, "lo_creat", 1, types, values, lengths, InvalidOid);
}

static inline Oid pgsql_lo_create(PGconn *conn, Oid lobjId)
{
	if (!php_io_can_yield()) {
		return lo_create(conn, lobjId);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_OID};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, lobjId);
	return (Oid) pgsql_lo_number(conn, "lo_create", 1, types, values, lengths, InvalidOid);
}

static inline int pgsql_lo_open(PGconn *conn, Oid lobjId, int mode)
{
	if (!php_io_can_yield()) {
		return lo_open(conn, lobjId, mode);
	}

	char a[4], b[4];
	const Oid types[2] = {PGSQL_OID_OID, PGSQL_OID_INT4};
	const char *values[2] = {a, b};
	const int lengths[2] = {4, 4};

	pgsql_put32(a, lobjId);
	pgsql_put32(b, (uint32_t) mode);
	return (int) pgsql_lo_number(conn, "lo_open", 2, types, values, lengths, -1);
}

static inline int pgsql_lo_close(PGconn *conn, int fd)
{
	if (!php_io_can_yield()) {
		return lo_close(conn, fd);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_INT4};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, (uint32_t) fd);
	return (int) pgsql_lo_number(conn, "lo_close", 1, types, values, lengths, -1);
}

static inline int pgsql_lo_read(PGconn *conn, int fd, char *buf, size_t len)
{
	if (!php_io_can_yield()) {
		return lo_read(conn, fd, buf, len);
	}

	if (len > (size_t) INT_MAX) {
		return -1;
	}

	char a[4], b[4];
	const Oid types[2] = {PGSQL_OID_INT4, PGSQL_OID_INT4};
	const char *values[2] = {a, b};
	const int lengths[2] = {4, 4};

	pgsql_put32(a, (uint32_t) fd);
	pgsql_put32(b, (uint32_t) len);

	PGresult *res = pgsql_lo_call(conn, "loread", 2, types, values, lengths);

	if (!res) {
		return -1;
	}

	int n = PQgetlength(res, 0, 0);

	if ((size_t) n > len) {
		n = (int) len;
	}
	memcpy(buf, PQgetvalue(res, 0, 0), n);
	PQclear(res);
	return n;
}

static inline int pgsql_lo_write(PGconn *conn, int fd, const char *buf, size_t len)
{
	if (!php_io_can_yield()) {
		return lo_write(conn, fd, buf, len);
	}

	if (len > (size_t) INT_MAX) {
		return -1;
	}

	char a[4];
	const Oid types[2] = {PGSQL_OID_INT4, PGSQL_OID_BYTEA};
	const char *values[2] = {a, buf};
	const int lengths[2] = {4, (int) len};

	pgsql_put32(a, (uint32_t) fd);
	return (int) pgsql_lo_number(conn, "lowrite", 2, types, values, lengths, -1);
}

static inline int pgsql_lo_lseek(PGconn *conn, int fd, int offset, int whence)
{
	if (!php_io_can_yield()) {
		return lo_lseek(conn, fd, offset, whence);
	}

	char a[4], b[4], c[4];
	const Oid types[3] = {PGSQL_OID_INT4, PGSQL_OID_INT4, PGSQL_OID_INT4};
	const char *values[3] = {a, b, c};
	const int lengths[3] = {4, 4, 4};

	pgsql_put32(a, (uint32_t) fd);
	pgsql_put32(b, (uint32_t) offset);
	pgsql_put32(c, (uint32_t) whence);
	return (int) pgsql_lo_number(conn, "lo_lseek", 3, types, values, lengths, -1);
}

static inline pg_int64 pgsql_lo_lseek64(PGconn *conn, int fd, pg_int64 offset, int whence)
{
	if (!php_io_can_yield()) {
		return lo_lseek64(conn, fd, offset, whence);
	}

	char a[4], b[8], c[4];
	const Oid types[3] = {PGSQL_OID_INT4, PGSQL_OID_INT8, PGSQL_OID_INT4};
	const char *values[3] = {a, b, c};
	const int lengths[3] = {4, 8, 4};

	pgsql_put32(a, (uint32_t) fd);
	pgsql_put64(b, (uint64_t) offset);
	pgsql_put32(c, (uint32_t) whence);
	return pgsql_lo_number(conn, "lo_lseek64", 3, types, values, lengths, -1);
}

static inline int pgsql_lo_tell(PGconn *conn, int fd)
{
	if (!php_io_can_yield()) {
		return lo_tell(conn, fd);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_INT4};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, (uint32_t) fd);
	return (int) pgsql_lo_number(conn, "lo_tell", 1, types, values, lengths, -1);
}

static inline pg_int64 pgsql_lo_tell64(PGconn *conn, int fd)
{
	if (!php_io_can_yield()) {
		return lo_tell64(conn, fd);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_INT4};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, (uint32_t) fd);
	return pgsql_lo_number(conn, "lo_tell64", 1, types, values, lengths, -1);
}

static inline int pgsql_lo_truncate(PGconn *conn, int fd, size_t len)
{
	if (!php_io_can_yield()) {
		return lo_truncate(conn, fd, len);
	}

	char a[4], b[4];
	const Oid types[2] = {PGSQL_OID_INT4, PGSQL_OID_INT4};
	const char *values[2] = {a, b};
	const int lengths[2] = {4, 4};

	if (len > (size_t) INT_MAX) {
		return -1;
	}
	pgsql_put32(a, (uint32_t) fd);
	pgsql_put32(b, (uint32_t) len);
	return (int) pgsql_lo_number(conn, "lo_truncate", 2, types, values, lengths, -1);
}

static inline int pgsql_lo_truncate64(PGconn *conn, int fd, pg_int64 len)
{
	if (!php_io_can_yield()) {
		return lo_truncate64(conn, fd, len);
	}

	char a[4], b[8];
	const Oid types[2] = {PGSQL_OID_INT4, PGSQL_OID_INT8};
	const char *values[2] = {a, b};
	const int lengths[2] = {4, 8};

	pgsql_put32(a, (uint32_t) fd);
	pgsql_put64(b, (uint64_t) len);
	return (int) pgsql_lo_number(conn, "lo_truncate64", 2, types, values, lengths, -1);
}

static inline int pgsql_lo_unlink(PGconn *conn, Oid lobjId)
{
	if (!php_io_can_yield()) {
		return lo_unlink(conn, lobjId);
	}

	char a[4];
	const Oid types[1] = {PGSQL_OID_OID};
	const char *values[1] = {a};
	const int lengths[1] = {4};

	pgsql_put32(a, lobjId);
	return (int) pgsql_lo_number(conn, "lo_unlink", 1, types, values, lengths, -1);
}

/* lo_import() and lo_export() read and write a file of this process in between: the
 * file goes through a plain file stream (never a wrapper: the name is a path), which
 * lets other requests run while the disk is slow. Without a way to yield they are libpq's. */
static inline Oid pgsql_lo_import_with_oid(PGconn *conn, const char *filename, Oid lobjId)
{
	if (!php_io_can_yield()) {
		return lobjId == InvalidOid ? lo_import(conn, filename) : lo_import_with_oid(conn, filename, lobjId);
	}

	php_stream *stream = php_stream_fopen(filename, "rb", NULL);
	char buffer[8192];
	ssize_t n;

	if (!stream) {
		return InvalidOid;
	}

	Oid oid = lobjId == InvalidOid ? pgsql_lo_creat(conn, INV_READ | INV_WRITE) : pgsql_lo_create(conn, lobjId);
	int fd = oid == InvalidOid ? -1 : pgsql_lo_open(conn, oid, INV_WRITE);

	if (fd < 0) {
		php_stream_close(stream);
		return InvalidOid;
	}

	while ((n = php_stream_read(stream, buffer, sizeof(buffer))) > 0) {
		if (pgsql_lo_write(conn, fd, buffer, (size_t) n) != n) {
			oid = InvalidOid;
			break;
		}
	}
	if (n < 0) {
		oid = InvalidOid;
	}
	php_stream_close(stream);
	if (pgsql_lo_close(conn, fd) < 0) {
		oid = InvalidOid;
	}
	return oid;
}

static inline int pgsql_lo_export(PGconn *conn, Oid lobjId, const char *filename)
{
	if (!php_io_can_yield()) {
		return lo_export(conn, lobjId, filename);
	}

	int fd = pgsql_lo_open(conn, lobjId, INV_READ);
	char buffer[8192];
	int n, ret = 1;

	if (fd < 0) {
		return -1;
	}

	php_stream *stream = php_stream_fopen(filename, "wb", NULL);

	if (!stream) {
		pgsql_lo_close(conn, fd);
		return -1;
	}

	while ((n = pgsql_lo_read(conn, fd, buffer, sizeof(buffer))) > 0) {
		if (php_stream_write(stream, buffer, (size_t) n) != (ssize_t) n) {
			ret = -1;
			break;
		}
	}
	if (n < 0) {
		ret = -1;
	}
	if (php_stream_close(stream) != 0 || pgsql_lo_close(conn, fd) < 0) {
		ret = -1;
	}
	return ret;
}

#endif
