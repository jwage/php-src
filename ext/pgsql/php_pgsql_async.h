/*
 * libpq blocks inside PQexec() and friends. When PHP can run other requests
 * during a wait (see php_io_wait()), the same calls are made with libpq's
 * non-blocking interface and the waiting is done by PHP.
 */
#ifndef PHP_PGSQL_ASYNC_H
#define PHP_PGSQL_ASYNC_H

#include "php_network.h"
#include <libpq-fe.h>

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

static inline PGresult *pgsql_exec(PGconn *conn, const char *query)
{
	if (!php_io_wait_can_yield()) {
		return PQexec(conn, query);
	}

	pgsql_wait_turn(conn);
	return PQsendQuery(conn, query) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_params(PGconn *conn, const char *command, int nParams,
	const Oid *paramTypes, const char *const *paramValues, const int *paramLengths,
	const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQexecParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat);
	}

	pgsql_wait_turn(conn);
	return PQsendQueryParams(conn, command, nParams, paramTypes, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_prepare(PGconn *conn, const char *name, const char *query,
	int nParams, const Oid *paramTypes)
{
	if (!php_io_wait_can_yield()) {
		return PQprepare(conn, name, query, nParams, paramTypes);
	}

	pgsql_wait_turn(conn);
	return PQsendPrepare(conn, name, query, nParams, paramTypes) ? pgsql_last_result(conn) : NULL;
}

static inline PGresult *pgsql_exec_prepared(PGconn *conn, const char *name, int nParams,
	const char *const *paramValues, const int *paramLengths, const int *paramFormats, int resultFormat)
{
	if (!php_io_wait_can_yield()) {
		return PQexecPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat);
	}

	pgsql_wait_turn(conn);
	return PQsendQueryPrepared(conn, name, nParams, paramValues, paramLengths, paramFormats, resultFormat)
		? pgsql_last_result(conn) : NULL;
}

/* PQconnectdb() */
static inline PGconn *pgsql_connect(const char *conninfo)
{
	if (!php_io_wait_can_yield()) {
		return PQconnectdb(conninfo);
	}

	PGconn *conn = PQconnectStart(conninfo);
	PostgresPollingStatusType status = PGRES_POLLING_WRITING;

	if (!conn || PQstatus(conn) == CONNECTION_BAD) {
		return conn;
	}

	for (int attempts = 0; status != PGRES_POLLING_OK && status != PGRES_POLLING_FAILED && attempts < 60; attempts++) {
		int events = status == PGRES_POLLING_READING ? PHP_POLLREADABLE : POLLOUT;
		int ready = php_io_wait(PQsocket(conn), events, 1000);

		if (ready < 0) {
			break;
		}
		if (ready > 0) {
			status = PQconnectPoll(conn);
		}
	}

	return conn;
}

#endif
