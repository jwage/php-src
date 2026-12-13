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
 * during a wait (see php_io_wait()), the same calls are made with libpq's
 * non-blocking interface and the waiting is done by PHP.
 */
#ifndef PHP_PGSQL_ASYNC_H
#define PHP_PGSQL_ASYNC_H

#include "php_network.h"
#include "php_offload.h"
#include "php_streams.h"
#include <libpq-fe.h>
#ifdef HAVE_LANGINFO_H
# include <langinfo.h>
#endif

/* The next result of a command sent with PQsend*(), or NULL when there are none. */
static inline PGresult *pgsql_next_result(PGconn *conn)
{
	if (!php_io_wait_can_yield()) {
		return PQgetResult(conn);
	}

	while (PQisBusy(conn)) {
		int events = php_io_wait(PQsocket(conn), PHP_POLLREADABLE, 1000);

		if (events < 0 || !PQconsumeInput(conn)) {
			break;
		}
	}

	return PQgetResult(conn);
}

/* A connection runs one command at a time. PQTRANS_ACTIVE is libpq's own state
 * for "a command was sent and its results are not all read yet", so while it holds,
 * the connection belongs to whichever request sent that command, and another request
 * that shares the connection waits for its turn instead of failing in libpq.
 *
 * This serializes commands, not transactions: two requests that share one
 * connection can still interleave statements between their commands, so a
 * connection must not be shared across concurrent requests when it carries a
 * transaction or session state (SET, search_path, prepared statements, advisory
 * locks). Persistent connections are never shared for that reason; only a
 * connection that user code keeps in a global of the worker script can be. */
static inline void pgsql_wait_turn(PGconn *conn)
{
	/* bounded: whoever owns the connection may be gone, the command then fails instead of hanging */
	for (int waited = 0; waited < 30000 && PQtransactionStatus(conn) == PQTRANS_ACTIVE; waited++) {
		/* no descriptor: a short sleep, during which other requests run */
		php_io_wait(-1, 0, 1);
	}
}

/* What PQexec() returns: the last result of a command that was sent. */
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

	while ((res = pgsql_next_result(conn))) {
		ExecStatusType status = PQresultStatus(res);

		PQclear(res);
		if (status == PGRES_COPY_IN || status == PGRES_COPY_OUT || status == PGRES_COPY_BOTH) {
			return false;
		}
	}

	return true;
}

/* PQflush() until everything is sent, in a connection that is in non-blocking
 * mode: 0 when done, -1 on error. With nothing to yield to, it sleeps between
 * attempts as before; otherwise it waits for the socket to take more (and reads
 * what the server sends meanwhile, as libpq's own blocking flush does). */
static inline int pgsql_flush(PGconn *conn)
{
	int ret;

	while ((ret = PQflush(conn)) == 1) {
		if (!php_io_wait_can_yield()) {
			usleep(10000);
			continue;
		}

		int events = php_io_wait(PQsocket(conn), POLLOUT | PHP_POLLREADABLE, 1000);

		if (events < 0 || ((events & PHP_POLLREADABLE) && !PQconsumeInput(conn))) {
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
	if (!was_nonblocking) {
		PQsetnonblocking(conn, 0);
	}
	return sent;
}

/* PQsendQuery(), waiting for the connection's turn, without blocking the process */
static inline int pgsql_send_query(PGconn *conn, const char *query)
{
	if (!php_io_wait_can_yield()) {
		return PQsendQuery(conn, query);
	}

	pgsql_wait_turn(conn);
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendQuery(conn, query), was_nonblocking);
}

static inline int pgsql_send_query_params(PGconn *conn, const char *command, int nParams,
	const Oid *paramTypes, const char *const *paramValues, const int *paramLengths,
	const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQsendQueryParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat);
	}

	pgsql_wait_turn(conn);
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn,
		PQsendQueryParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat),
		was_nonblocking);
}

static inline int pgsql_send_prepare(PGconn *conn, const char *name, const char *query,
	int nParams, const Oid *paramTypes)
{
	if (!php_io_wait_can_yield()) {
		return PQsendPrepare(conn, name, query, nParams, paramTypes);
	}

	pgsql_wait_turn(conn);
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendPrepare(conn, name, query, nParams, paramTypes), was_nonblocking);
}

static inline int pgsql_send_query_prepared(PGconn *conn, const char *name, int nParams,
	const char *const *paramValues, const int *paramLengths, const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQsendQueryPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat);
	}

	pgsql_wait_turn(conn);
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn,
		PQsendQueryPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat),
		was_nonblocking);
}

static inline PGresult *pgsql_exec(PGconn *conn, const char *query)
{
	if (!php_io_wait_can_yield()) {
		return PQexec(conn, query);
	}

	return pgsql_send_query(conn, query) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_params(PGconn *conn, const char *command, int nParams,
	const Oid *paramTypes, const char *const *paramValues, const int *paramLengths,
	const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQexecParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat);
	}

	return pgsql_send_query_params(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_prepare(PGconn *conn, const char *name, const char *query,
	int nParams, const Oid *paramTypes)
{
	if (!php_io_wait_can_yield()) {
		return PQprepare(conn, name, query, nParams, paramTypes);
	}

	return pgsql_send_prepare(conn, name, query, nParams, paramTypes) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_prepared(PGconn *conn, const char *name, int nParams,
	const char *const *paramValues, const int *paramLengths, const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQexecPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat);
	}

	return pgsql_send_query_prepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

#ifdef LIBPQ_HAS_CLOSE_PREPARED
/* PQclosePrepared() and PQclosePortal() */
static inline PGresult *pgsql_close_prepared(PGconn *conn, const char *name)
{
	if (!php_io_wait_can_yield()) {
		return PQclosePrepared(conn, name);
	}

	pgsql_wait_turn(conn);
	int was_nonblocking = pgsql_send_begin(conn);
	return pgsql_send_end(conn, PQsendClosePrepared(conn, name), was_nonblocking) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_close_portal(PGconn *conn, const char *name)
{
	if (!php_io_wait_can_yield()) {
		return PQclosePortal(conn, name);
	}

	pgsql_wait_turn(conn);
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
 * waits, and the socket is waited for through the IO wait hook. The connection is
 * not used by anything else until it is connected, so the thread owns it for the
 * length of one call. */
typedef struct {
	const char *conninfo;
	PGconn *conn;
	PostgresPollingStatusType status;
	int result;
	int op;
} pgsql_connect_job;

enum { PGSQL_JOB_START, PGSQL_JOB_POLL, PGSQL_JOB_RESET_START, PGSQL_JOB_RESET_POLL
#ifdef LIBPQ_HAS_ASYNC_CANCEL
	, PGSQL_JOB_CANCEL_START, PGSQL_JOB_CANCEL_POLL
#endif
};

/* plain C, runs on a helper thread */
static void pgsql_connect_job_run(void *arg)
{
	pgsql_connect_job *job = arg;

	switch (job->op) {
		case PGSQL_JOB_START:
			job->conn = PQconnectStart(job->conninfo);
			break;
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

static inline void pgsql_connect_job_do(pgsql_connect_job *job)
{
	if (!php_io_wait_can_yield()) {
		pgsql_connect_job_run(job);
		return;
	}

	/* a request that ends while the thread works on a connection it has just made
	 * would lose it */
	zend_try {
		php_offload_run(pgsql_connect_job_run, job);
	} zend_catch {
		if (job->op == PGSQL_JOB_START && job->conn) {
			PQfinish(job->conn);
		}
		zend_bailout();
	} zend_end_try();
}

static inline PGconn *pgsql_connect_start(const char *conninfo)
{
	pgsql_connect_job job = {.conninfo = conninfo, .op = PGSQL_JOB_START};

	pgsql_connect_job_do(&job);
	return job.conn;
}

static inline PostgresPollingStatusType pgsql_connect_poll(PGconn *conn)
{
	pgsql_connect_job job = {.conn = conn, .op = PGSQL_JOB_POLL};

	pgsql_connect_job_do(&job);
	return job.status;
}

/* How long a connection attempt may take, in milliseconds: the connect_timeout of
 * the connection string (libpq never raises the wait of 2 seconds or less, which
 * is its own rule), times the number of hosts, as libpq restarts the timeout for
 * each host; without one, the attempt is bounded by an arbitrary minute. */
static inline int pgsql_connect_timeout_ms(PGconn *conn)
{
	int timeout = 0, hosts = 1;
	PQconninfoOption *options = PQconninfo(conn);

	if (options) {
		for (PQconninfoOption *o = options; o->keyword; o++) {
			if (!o->val) {
				continue;
			}
			if (strcmp(o->keyword, "connect_timeout") == 0) {
				timeout = atoi(o->val);
			} else if (strcmp(o->keyword, "host") == 0) {
				for (const char *p = o->val; *p; p++) {
					hosts += *p == ',';
				}
			}
		}
		PQconninfoFree(options);
	}

	return timeout > 0 ? (timeout < 2 ? 2 : timeout) * 1000 * hosts : 60000;
}

/* Drives a connection that was started (PQconnectStart() or PQresetStart()) to the
 * end: the connection is connected (status OK) or has failed (status BAD). */
static inline void pgsql_connect_finish(PGconn *conn, bool reset)
{
	PostgresPollingStatusType status = PGRES_POLLING_WRITING;
	int budget = pgsql_connect_timeout_ms(conn);

	while (status != PGRES_POLLING_OK && status != PGRES_POLLING_FAILED && budget > 0) {
		php_socket_t fd = PQsocket(conn);

		if (fd >= 0) {
			int events = status == PGRES_POLLING_READING ? PHP_POLLREADABLE : POLLOUT;
			int ready = php_io_wait(fd, events, budget < 1000 ? budget : 1000);

			if (ready < 0) {
				break;
			}
			if (ready == 0) {
				budget -= 1000;
				continue;
			}
		}

		if (reset) {
			pgsql_connect_job job = {.conn = conn, .op = PGSQL_JOB_RESET_POLL};
			pgsql_connect_job_do(&job);
			status = job.status;
		} else {
			status = pgsql_connect_poll(conn);
		}
	}
}

/* PQconnectdb() */
static inline PGconn *pgsql_connect(const char *conninfo)
{
	if (!php_io_wait_can_yield()) {
		return PQconnectdb(conninfo);
	}

	PGconn *conn = pgsql_connect_start(conninfo);

	if (!conn || PQstatus(conn) == CONNECTION_BAD) {
		return conn;
	}

	pgsql_connect_finish(conn, false);
	return conn;
}

/* PQreset() */
static inline void pgsql_reset(PGconn *conn)
{
	if (!php_io_wait_can_yield()) {
		PQreset(conn);
		return;
	}

	pgsql_connect_job job = {.conn = conn, .op = PGSQL_JOB_RESET_START};

	pgsql_connect_job_do(&job);
	if (job.result) {
		pgsql_connect_finish(conn, true);
	}
}

/* A connection that is kept (a persistent one) is made ready for the next request:
 * what is left of its commands is read and thrown away. A request that was cut off
 * (it timed out, or died) in the middle of a command must not wait for the server to
 * finish it, and a connection in the middle of a COPY can not be drained at all: both
 * get a new connection instead. */
static inline void pgsql_make_idle(PGconn *conn, bool cut_off)
{
	if ((cut_off && PQtransactionStatus(conn) == PQTRANS_ACTIVE) || !pgsql_drain_results(conn)) {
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
	if (!php_io_wait_can_yield()) {
		PGcancel *cancel = PQgetCancel(conn);
		int ret = PQcancel(cancel, errbuf, errbufsize);

		PQfreeCancel(cancel);
		return ret;
	}

	PGcancelConn *cancel = PQcancelCreate(conn);
	pgsql_connect_job job = {.conn = (PGconn *) cancel, .op = PGSQL_JOB_CANCEL_START};

	pgsql_connect_job_do(&job);
	if (job.result) {
		PostgresPollingStatusType status = PGRES_POLLING_WRITING;
		int budget = pgsql_connect_timeout_ms(conn);

		while (status != PGRES_POLLING_OK && status != PGRES_POLLING_FAILED && budget > 0) {
			int events = status == PGRES_POLLING_READING ? PHP_POLLREADABLE : POLLOUT;
			int ready = php_io_wait(PQcancelSocket(cancel), events, budget < 1000 ? budget : 1000);

			if (ready < 0) {
				break;
			}
			if (ready == 0) {
				budget -= 1000;
				continue;
			}
			job.op = PGSQL_JOB_CANCEL_POLL;
			pgsql_connect_job_do(&job);
			status = job.status;
		}
	}

	int ok = PQcancelStatus(cancel) == CONNECTION_OK;

	if (!ok) {
		snprintf(errbuf, errbufsize, "%s", PQcancelErrorMessage(cancel));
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

	php_offload_run(pgsql_cancel_job_run, &job);
	PQfreeCancel(job.cancel);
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
		return PQgetCopyData(conn, buffer, 0);
	}

	for (;;) {
		int ret = PQgetCopyData(conn, buffer, 1);

		if (ret != 0) {
			return ret;
		}
		if (php_io_wait(PQsocket(conn), PHP_POLLREADABLE, 1000) < 0 || !PQconsumeInput(conn)) {
			return -2;
		}
	}
}

/* Waits until a flush of the connection's output has a chance to go on. */
static inline int pgsql_wait_writable(PGconn *conn)
{
	int events = php_io_wait(PQsocket(conn), POLLOUT | PHP_POLLREADABLE, 1000);

	return events < 0 || ((events & PHP_POLLREADABLE) && !PQconsumeInput(conn)) ? -1 : 0;
}

/* PQputCopyData() queues the data and sends it in pieces of 8 kB as it goes. Called in
 * non-blocking mode it says 0 when it can not queue more yet, and the wait for that is
 * ours. What is still queued at the end of the copy goes out with PQputCopyEnd(). The
 * connection stays in non-blocking mode until then, so that rows are not sent one by one:
 * libpq's own calls (PQexec() and the like) do not mind. */
static inline int pgsql_put_copy_data(PGconn *conn, const char *buffer, int nbytes)
{
	if (!php_io_wait_can_yield()) {
		return PQputCopyData(conn, buffer, nbytes);
	}

	int ret;

	PQsetnonblocking(conn, 1);
	while ((ret = PQputCopyData(conn, buffer, nbytes)) == 0) {
		if (pgsql_wait_writable(conn) < 0) {
			return -1;
		}
	}
	return ret;
}

static inline int pgsql_put_copy_end(PGconn *conn, const char *errormsg)
{
	if (!php_io_wait_can_yield()) {
		return PQputCopyEnd(conn, errormsg);
	}

	int ret;

	PQsetnonblocking(conn, 1);
	while ((ret = PQputCopyEnd(conn, errormsg)) == 0) {
		if (pgsql_wait_writable(conn) < 0) {
			return -1;
		}
	}
	if (ret < 0 || pgsql_flush(conn) != 0) {
		ret = -1;
	}
	/* everything is sent: back to blocking mode, which libpq switches to only then */
	PQsetnonblocking(conn, 0);
	return ret;
}

/* PQputline() */
static inline int pgsql_putline(PGconn *conn, const char *string)
{
	if (!php_io_wait_can_yield()) {
		return PQputline(conn, string);
	}

	return pgsql_put_copy_data(conn, string, (int) strlen(string)) == 1 ? 0 : EOF;
}

/* PQendcopy(): 0 when the copy is over and the server has said so. */
static inline int pgsql_end_copy(PGconn *conn)
{
	if (!php_io_wait_can_yield()) {
		return PQendcopy(conn);
	}

	/* a copy in ends with PQputCopyEnd(); for anything else, PQendcopy() says it */
	if (pgsql_put_copy_end(conn, NULL) != 1) {
		return PQendcopy(conn);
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
	if (!php_io_wait_can_yield()) {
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
