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

/* A C provider for the IO hooks (main/php_io_hooks.h), for tests of the core.
 *
 * The provider counts and logs every operation that reaches it and answers each type the way a
 * test configured it (by default Unsupported, which makes the core do the work itself). The
 * helpers below run one operation through the core's wrappers, so a phpt can tell what the
 * provider saw and what the caller got back, with and without a provider installed.
 *
 * The state is thread local: with ZTS each thread has its own provider, as FG(io_hooks) does. */

#include "php_test.h"
#include "io_hooks_arginfo.h"
#include "main/php_io_hooks.h"
#include "ext/standard/file.h"
#include "zend_exceptions.h"

#include <errno.h>
#include <string.h>
#include <signal.h>
#include <sys/socket.h>
#include <netinet/in.h>
#include <arpa/inet.h>
#include <netdb.h>
#include <unistd.h>
#include <sys/wait.h>
#if defined(ZTS)
# include <pthread.h>
#endif

/* The constants io_hooks.stub.php registers must follow the core's */
_Static_assert(PHP_POLL_READ == 1 && PHP_POLL_WRITE == 2 && PHP_POLL_ERROR == 4 && PHP_POLL_HUP == 8,
	"the event numbers of io_hooks.stub.php follow PHP_POLL_*");
_Static_assert(PHP_IO_HOOKS_F_FILES == 1 && PHP_IO_HOOKS_F_DIRECT_DATA == 2 && PHP_IO_HOOKS_F_DIRECT_ACCEPT == 4,
	"the flag numbers of io_hooks.stub.php follow PHP_IO_HOOKS_F_*");

typedef enum {
	ZT_IO_ANSWER_UNSUPPORTED,
	ZT_IO_ANSWER_DONE,
	ZT_IO_ANSWER_READY,
	ZT_IO_ANSWER_TIMEOUT,
	ZT_IO_ANSWER_INTERRUPTED,
	ZT_IO_ANSWER_CANCELLED,
	ZT_IO_ANSWER_THROW,
	ZT_IO_ANSWER_DATA,
	ZT_IO_ANSWER_FAKE,
} zt_io_answer_mode;

#define ZT_IO_N_OPS (PHP_IO_OP_ANY + 1)
#define ZT_IO_LOG_MAX 64

static const char *const zt_io_op_names[ZT_IO_N_OPS] = {
	"poll", "timer", "read", "write", "recv", "send", "accept", "connect",
	"getaddrinfo", "getnameinfo", "fsync", "waitpid", "sigwait", "any",
};

static const struct {
	const char *name;
	zt_io_answer_mode mode;
} zt_io_answer_names[] = {
	{ "unsupported", ZT_IO_ANSWER_UNSUPPORTED },
	{ "done", ZT_IO_ANSWER_DONE },
	{ "ready", ZT_IO_ANSWER_READY },
	{ "timeout", ZT_IO_ANSWER_TIMEOUT },
	{ "interrupted", ZT_IO_ANSWER_INTERRUPTED },
	{ "cancelled", ZT_IO_ANSWER_CANCELLED },
	{ "throw", ZT_IO_ANSWER_THROW },
	{ "data", ZT_IO_ANSWER_DATA },
	{ "fake", ZT_IO_ANSWER_FAKE },
};

typedef struct {
	zt_io_answer_mode mode;
	int64_t res;
	int error;
} zt_io_answer;

typedef struct {
	php_io_hooks hooks;
	bool installed;
	bool announce_shutdown;
	uint32_t dtor_calls;
	uint32_t calls[ZT_IO_N_OPS];
	zt_io_answer answers[ZT_IO_N_OPS];
	/* The last operation of each type, as the provider saw it */
	struct {
		php_socket_t fd;
		uint32_t events;
		uint32_t flags;
		bool has_stream;
		bool has_handle;
		bool nonblocking;
		bool infinite;
		zend_hrtime_t remaining_ns;
	} last[ZT_IO_N_OPS];
	uint32_t log_len;
	uint8_t log[ZT_IO_LOG_MAX];
} zt_io_provider;

ZEND_TLS zt_io_provider zt_io;

static void zt_io_clear_records(void)
{
	memset(zt_io.calls, 0, sizeof(zt_io.calls));
	memset(zt_io.answers, 0, sizeof(zt_io.answers));
	memset(zt_io.last, 0, sizeof(zt_io.last));
	zt_io.log_len = 0;
}

static zend_result zt_io_fake_addrinfo(const php_io_op *op)
{
	/* One malloc() block with the address behind the addrinfo */
	struct addrinfo *ai = calloc(1, sizeof(*ai) + sizeof(struct sockaddr_in));
	struct sockaddr_in *sin = (struct sockaddr_in *) (ai + 1);

	sin->sin_family = AF_INET;
	sin->sin_port = 0;
	sin->sin_addr.s_addr = htonl(0x0a0b0c0d); /* 10.11.12.13 */
	ai->ai_family = AF_INET;
	ai->ai_socktype = SOCK_STREAM;
	ai->ai_addrlen = sizeof(*sin);
	ai->ai_addr = (struct sockaddr *) sin;
	php_io_addrinfo_register(ai);
	*op->u.getaddrinfo.res = ai;
	return SUCCESS;
}

static zend_result zt_io_run(php_io_hooks *hooks, php_io_op *op, php_io_op_result *result)
{
	zt_io_provider *p = ZEND_CONTAINER_OF(hooks, zt_io_provider, hooks);
	zt_io_answer *a = &p->answers[op->type];

	p->calls[op->type]++;
	if (p->log_len < ZT_IO_LOG_MAX) {
		p->log[p->log_len++] = (uint8_t) op->type;
	}
	p->last[op->type].fd = op->fd;
	p->last[op->type].flags = op->flags;
	p->last[op->type].events = op->type == PHP_IO_OP_POLL ? op->u.poll.events : op->ready_events;
	p->last[op->type].has_stream = op->stream != NULL;
	p->last[op->type].has_handle = op->handle != NULL;
	p->last[op->type].nonblocking = op->deadline.hrtime == 0;
	p->last[op->type].infinite = php_deadline_is_infinite(&op->deadline);
	p->last[op->type].remaining_ns = p->last[op->type].nonblocking || p->last[op->type].infinite
			? 0 : php_io_deadline_remaining(&op->deadline, zend_hrtime());

	result->index = 0;
	result->res = a->res;
	result->error = a->error;

	switch (a->mode) {
		case ZT_IO_ANSWER_UNSUPPORTED:
			result->status = PHP_IO_UNSUPPORTED;
			return SUCCESS;
		case ZT_IO_ANSWER_DONE:
			result->status = PHP_IO_DONE;
			break;
		case ZT_IO_ANSWER_READY:
			result->status = PHP_IO_READY;
			break;
		case ZT_IO_ANSWER_TIMEOUT:
			result->status = PHP_IO_TIMEOUT;
			return SUCCESS;
		case ZT_IO_ANSWER_INTERRUPTED:
			result->status = PHP_IO_INTERRUPTED;
			return SUCCESS;
		case ZT_IO_ANSWER_CANCELLED:
			result->status = PHP_IO_CANCELLED;
			return SUCCESS;
		case ZT_IO_ANSWER_THROW:
			/* The provider's way to cancel the caller: an exception and FAILURE, never a bailout */
			zend_throw_exception(NULL, "zend_test IO provider cancelled the operation", 0);
			return FAILURE;
		case ZT_IO_ANSWER_DATA:
		case ZT_IO_ANSWER_FAKE:
			result->status = PHP_IO_DONE;
			result->error = 0;
			if (a->mode == ZT_IO_ANSWER_DATA && (op->type == PHP_IO_OP_READ || op->type == PHP_IO_OP_RECV)) {
				static const char data[] = "provider";
				size_t n = MIN(op->u.io.len, sizeof(data) - 1);
				memcpy(op->u.io.buf, data, n);
				result->res = (int64_t) n;
			} else if (a->mode == ZT_IO_ANSWER_DATA && (op->type == PHP_IO_OP_WRITE || op->type == PHP_IO_OP_SEND)) {
				result->res = (int64_t) op->u.io.len;
			} else if (op->type == PHP_IO_OP_GETADDRINFO) {
				zt_io_fake_addrinfo(op);
				result->res = 0;
			} else if (op->type == PHP_IO_OP_GETNAMEINFO) {
				snprintf(op->u.getnameinfo.host, op->u.getnameinfo.hostlen, "provider.example");
				if (op->u.getnameinfo.service) {
					snprintf(op->u.getnameinfo.service, op->u.getnameinfo.servicelen, "provider");
				}
				result->res = 0;
			} else if (op->type == PHP_IO_OP_WAITPID) {
				*op->u.waitpid.status = 7 << 8; /* exited with 7 */
				result->res = op->u.waitpid.pid;
			} else {
				/* Nothing to fake for the type: as Done with the configured result */
			}
			break;
	}

	if (op->type == PHP_IO_OP_ANY && result->status != PHP_IO_UNSUPPORTED) {
		/* The first member completes, with its own events */
		php_io_op *first = op->u.any.ops[0];
		op->u.any.results[0].status = result->status;
		op->u.any.results[0].index = 0;
		op->u.any.results[0].res = first->type == PHP_IO_OP_POLL ? first->u.poll.events : 0;
		op->u.any.results[0].error = 0;
		op->u.any.n_results = 1;
		result->res = op->u.any.results[0].res;
	}
	return SUCCESS;
}

static void zt_io_dtor(php_io_hooks *hooks)
{
	zt_io_provider *p = ZEND_CONTAINER_OF(hooks, zt_io_provider, hooks);

	p->installed = false;
	p->dtor_calls++;
	if (p->announce_shutdown) {
		p->announce_shutdown = false;
		php_printf("zend_test IO provider: dtor called\n");
	}
}

static const php_io_hooks_ops zt_io_ops = {
	.run = zt_io_run,
	.add = NULL,
	.remove = NULL,
	.dtor = zt_io_dtor,
};

/* Argument helpers */

static php_deadline zt_io_deadline(zend_long ms)
{
	php_deadline dl;

	if (ms < 0) {
		php_deadline_init_infinite(&dl);
	} else if (ms == 0) {
		php_deadline_init_nonblock(&dl);
	} else {
		dl = php_io_deadline_from_ms(ms);
	}
	return dl;
}

static php_stream *zt_io_stream_from_zval(zval *zv, php_socket_t *fd)
{
	php_stream *stream;

	php_stream_from_zval_no_verify(stream, zv);
	if (!stream) {
		zend_argument_type_error(1, "must be a stream resource");
		return NULL;
	}
	if (php_stream_cast(stream, PHP_STREAM_AS_FD | PHP_STREAM_CAST_INTERNAL, (void *) fd, 0) != SUCCESS) {
		zend_argument_value_error(1, "must be a stream with a file descriptor");
		return NULL;
	}
	return stream;
}

static void zt_io_ret(zval *return_value, zend_long ret)
{
	int err = errno;

	bool has_errno = ret < 0 || (ret == 0 && err == ETIMEDOUT);
	const char *name = "";

	if (has_errno) {
		switch (err) {
			case ETIMEDOUT: name = "ETIMEDOUT"; break;
			case ECANCELED: name = "ECANCELED"; break;
			case EINTR: name = "EINTR"; break;
			case EAGAIN: name = "EAGAIN"; break;
			case ENOTSUP: name = "ENOTSUP"; break;
			case EPIPE: name = "EPIPE"; break;
			case ECHILD: name = "ECHILD"; break;
			case EBADF: name = "EBADF"; break;
			case ECONNREFUSED: name = "ECONNREFUSED"; break;
			case EIO: name = "EIO"; break;
			default: name = "other"; break;
		}
	}
	array_init(return_value);
	add_assoc_long(return_value, "ret", ret);
	add_assoc_long(return_value, "errno", has_errno ? err : 0);
	add_assoc_string(return_value, "errno_name", name);
}

/* Provider control */

ZEND_FUNCTION(zend_test_io_provider_install)
{
	zend_long flags = 0;

	ZEND_PARSE_PARAMETERS_START(0, 1)
		Z_PARAM_OPTIONAL
		Z_PARAM_LONG(flags)
	ZEND_PARSE_PARAMETERS_END();

	bool announce = zt_io.announce_shutdown;
	zt_io_clear_records();
	zt_io.hooks.ops = &zt_io_ops;
	zt_io.hooks.flags = (uint32_t) flags;
	zt_io.announce_shutdown = announce;
	if (php_io_hooks_register(&zt_io.hooks) == FAILURE) {
		RETURN_FALSE;
	}
	zt_io.installed = true;
	RETURN_TRUE;
}

ZEND_FUNCTION(zend_test_io_provider_uninstall)
{
	ZEND_PARSE_PARAMETERS_NONE();

	if (!zt_io.installed || php_io_hooks_current() != &zt_io.hooks) {
		RETURN_FALSE;
	}
	RETURN_BOOL(php_io_hooks_register(NULL) == SUCCESS);
}

ZEND_FUNCTION(zend_test_io_provider_active)
{
	ZEND_PARSE_PARAMETERS_NONE();

	RETURN_BOOL(php_io_hooks_active());
}

ZEND_FUNCTION(zend_test_io_provider_answer)
{
	zend_string *op_name, *answer_name;
	zend_long res = 0, error = 0;

	ZEND_PARSE_PARAMETERS_START(2, 4)
		Z_PARAM_STR(op_name)
		Z_PARAM_STR(answer_name)
		Z_PARAM_OPTIONAL
		Z_PARAM_LONG(res)
		Z_PARAM_LONG(error)
	ZEND_PARSE_PARAMETERS_END();

	int op = -1;
	for (int i = 0; i < ZT_IO_N_OPS; i++) {
		if (zend_string_equals_cstr(op_name, zt_io_op_names[i], strlen(zt_io_op_names[i]))) {
			op = i;
		}
	}
	if (op < 0) {
		zend_argument_value_error(1, "must be an operation name");
		RETURN_THROWS();
	}
	for (size_t i = 0; i < sizeof(zt_io_answer_names) / sizeof(zt_io_answer_names[0]); i++) {
		if (zend_string_equals_cstr(answer_name, zt_io_answer_names[i].name, strlen(zt_io_answer_names[i].name))) {
			zt_io.answers[op].mode = zt_io_answer_names[i].mode;
			zt_io.answers[op].res = res;
			zt_io.answers[op].error = (int) error;
			return;
		}
	}
	zend_argument_value_error(2, "must be an answer name");
}

ZEND_FUNCTION(zend_test_io_provider_stats)
{
	ZEND_PARSE_PARAMETERS_NONE();

	zval calls, last, log;

	array_init(return_value);
	array_init(&calls);
	array_init(&last);
	for (int i = 0; i < ZT_IO_N_OPS; i++) {
		add_assoc_long(&calls, zt_io_op_names[i], zt_io.calls[i]);
		if (zt_io.calls[i]) {
			zval l;
			array_init(&l);
			add_assoc_long(&l, "fd", zt_io.last[i].fd);
			add_assoc_long(&l, "events", zt_io.last[i].events);
			add_assoc_long(&l, "flags", zt_io.last[i].flags);
			add_assoc_bool(&l, "stream", zt_io.last[i].has_stream);
			add_assoc_bool(&l, "handle", zt_io.last[i].has_handle);
			add_assoc_bool(&l, "nonblocking", zt_io.last[i].nonblocking);
			add_assoc_bool(&l, "infinite", zt_io.last[i].infinite);
			add_assoc_long(&l, "remaining_ms", (zend_long) (zt_io.last[i].remaining_ns / 1000000));
			add_assoc_zval(&last, zt_io_op_names[i], &l);
		}
	}
	array_init(&log);
	for (uint32_t i = 0; i < zt_io.log_len; i++) {
		add_next_index_string(&log, zt_io_op_names[zt_io.log[i]]);
	}
	add_assoc_zval(return_value, "calls", &calls);
	add_assoc_zval(return_value, "last", &last);
	add_assoc_zval(return_value, "log", &log);
	add_assoc_long(return_value, "dtor_calls", zt_io.dtor_calls);
}

ZEND_FUNCTION(zend_test_io_provider_reset)
{
	ZEND_PARSE_PARAMETERS_NONE();

	zt_io_clear_records();
}

ZEND_FUNCTION(zend_test_io_provider_announce_shutdown)
{
	bool announce = true;

	ZEND_PARSE_PARAMETERS_START(0, 1)
		Z_PARAM_OPTIONAL
		Z_PARAM_BOOL(announce)
	ZEND_PARSE_PARAMETERS_END();

	zt_io.announce_shutdown = announce;
}

#ifdef ZTS
typedef struct {
	bool active;
	bool installed;
} zt_io_thread_result;

static void *zt_io_thread_main(void *arg)
{
	zt_io_thread_result *r = arg;

	/* A thread of its own: its own FG(io_hooks), and its own copy of the provider state */
	ts_resource(0);
	r->active = php_io_hooks_active();
	r->installed = zt_io.installed;
	ts_free_thread();
	return NULL;
}
#endif

/* Whether a thread other than this one sees the provider installed here */
ZEND_FUNCTION(zend_test_io_provider_in_other_thread)
{
	ZEND_PARSE_PARAMETERS_NONE();

#ifdef ZTS
	zt_io_thread_result r = { true, true };
	pthread_t thread;

	if (pthread_create(&thread, NULL, zt_io_thread_main, &r) != 0) {
		zend_throw_error(NULL, "Could not create a thread");
		RETURN_THROWS();
	}
	pthread_join(thread, NULL);
	array_init(return_value);
	add_assoc_bool(return_value, "zts", true);
	add_assoc_bool(return_value, "active", r.active);
	add_assoc_bool(return_value, "provider_state", r.installed);
#else
	array_init(return_value);
	add_assoc_bool(return_value, "zts", false);
#endif
}

/* Operations, through the core's wrappers */

ZEND_FUNCTION(zend_test_io_sleep)
{
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	bool interrupted = false;
	zend_hrtime_t start = zend_hrtime();
	zend_result rc = php_io_sleep(zt_io_deadline(ms), &interrupted);

	if (rc == FAILURE) {
		RETURN_THROWS();
	}
	array_init(return_value);
	add_assoc_bool(return_value, "interrupted", interrupted);
	add_assoc_long(return_value, "elapsed_ms", (zend_long) ((zend_hrtime() - start) / 1000000));
}

ZEND_FUNCTION(zend_test_io_poll)
{
	zval *zstream;
	zend_long events, ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_RESOURCE(zstream)
		Z_PARAM_LONG(events)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	php_socket_t fd;
	php_stream *stream = zt_io_stream_from_zval(zstream, &fd);
	if (!stream) {
		RETURN_THROWS();
	}
	php_deadline dl = zt_io_deadline(ms);
	zend_hrtime_t start = zend_hrtime();
	int ret = php_io_poll(stream, fd, (uint32_t) events, &dl);
	zt_io_ret(return_value, ret);
	add_assoc_long(return_value, "elapsed_ms", (zend_long) ((zend_hrtime() - start) / 1000000));
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

/* kind: read or recv */
static void zt_io_read_impl(INTERNAL_FUNCTION_PARAMETERS, bool use_recv)
{
	zval *zstream;
	zend_long len, ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_RESOURCE(zstream)
		Z_PARAM_LONG(len)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	if (len < 1 || len > 65536) {
		zend_argument_value_error(2, "must be between 1 and 65536");
		RETURN_THROWS();
	}
	php_socket_t fd;
	php_stream *stream = zt_io_stream_from_zval(zstream, &fd);
	if (!stream) {
		RETURN_THROWS();
	}
	char *buf = emalloc(len);
	php_deadline dl = zt_io_deadline(ms);
	ssize_t ret = use_recv ? php_io_recv(stream, fd, buf, len, 0, &dl)
			: php_io_read(stream, (int) fd, buf, len, &dl);
	zt_io_ret(return_value, ret);
	if (ret >= 0) {
		add_assoc_stringl(return_value, "data", buf, ret);
	}
	efree(buf);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

static void zt_io_write_impl(INTERNAL_FUNCTION_PARAMETERS, bool use_send)
{
	zval *zstream;
	zend_string *data;
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_RESOURCE(zstream)
		Z_PARAM_STR(data)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	php_socket_t fd;
	php_stream *stream = zt_io_stream_from_zval(zstream, &fd);
	if (!stream) {
		RETURN_THROWS();
	}
	php_deadline dl = zt_io_deadline(ms);
	ssize_t ret = use_send ? php_io_send(stream, fd, ZSTR_VAL(data), ZSTR_LEN(data), 0, &dl)
			: php_io_write(stream, (int) fd, ZSTR_VAL(data), ZSTR_LEN(data), &dl);
	zt_io_ret(return_value, ret);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

ZEND_FUNCTION(zend_test_io_read) { zt_io_read_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, false); }
ZEND_FUNCTION(zend_test_io_recv) { zt_io_read_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, true); }
ZEND_FUNCTION(zend_test_io_write) { zt_io_write_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, false); }
ZEND_FUNCTION(zend_test_io_send) { zt_io_write_impl(INTERNAL_FUNCTION_PARAM_PASSTHRU, true); }

ZEND_FUNCTION(zend_test_io_accept)
{
	zval *zstream;
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_RESOURCE(zstream)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	php_socket_t fd;
	php_stream *stream = zt_io_stream_from_zval(zstream, &fd);
	if (!stream) {
		RETURN_THROWS();
	}
	struct sockaddr_storage sa;
	socklen_t salen = sizeof(sa);
	php_deadline dl = zt_io_deadline(ms);
	php_socket_t client = php_io_accept(stream, fd, (struct sockaddr *) &sa, &salen, &dl);
	zt_io_ret(return_value, client);
	if (client >= 0) {
		close(client);
	}
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

ZEND_FUNCTION(zend_test_io_connect)
{
	char *host;
	size_t host_len;
	zend_long port, ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_STRING(host, host_len)
		Z_PARAM_LONG(port)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	struct sockaddr_in sin = { .sin_family = AF_INET, .sin_port = htons((uint16_t) port) };
	if (inet_pton(AF_INET, host, &sin.sin_addr) != 1) {
		zend_argument_value_error(1, "must be an IPv4 address");
		RETURN_THROWS();
	}
	int fd = socket(AF_INET, SOCK_STREAM, 0);
	if (fd < 0) {
		zend_throw_error(NULL, "socket() failed");
		RETURN_THROWS();
	}
	php_deadline dl = zt_io_deadline(ms);
	int ret = php_io_connect(NULL, fd, (struct sockaddr *) &sin, sizeof(sin), &dl);
	zt_io_ret(return_value, ret);
	close(fd);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

ZEND_FUNCTION(zend_test_io_getaddrinfo)
{
	char *node;
	size_t node_len;
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_STRING(node, node_len)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	struct addrinfo hints = { .ai_family = AF_INET, .ai_socktype = SOCK_STREAM }, *res = NULL;
	php_deadline dl = zt_io_deadline(ms);
	int ret = php_io_getaddrinfo(node, NULL, &hints, &res, &dl);

	if (EG(exception)) {
		RETURN_THROWS();
	}
	array_init(return_value);
	add_assoc_long(return_value, "ret", ret);
	zval addrs;
	array_init(&addrs);
	for (struct addrinfo *ai = ret == 0 ? res : NULL; ai; ai = ai->ai_next) {
		if (ai->ai_family == AF_INET) {
			char ip[INET_ADDRSTRLEN];
			inet_ntop(AF_INET, &((struct sockaddr_in *) ai->ai_addr)->sin_addr, ip, sizeof(ip));
			add_next_index_string(&addrs, ip);
		}
	}
	add_assoc_zval(return_value, "addresses", &addrs);
	if (res) {
		php_io_freeaddrinfo(res);
	}
}

ZEND_FUNCTION(zend_test_io_getnameinfo)
{
	char *ip;
	size_t ip_len;
	zend_long ms;

	ZEND_PARSE_PARAMETERS_START(2, 2)
		Z_PARAM_STRING(ip, ip_len)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	struct sockaddr_in sin = { .sin_family = AF_INET };
	if (inet_pton(AF_INET, ip, &sin.sin_addr) != 1) {
		zend_argument_value_error(1, "must be an IPv4 address");
		RETURN_THROWS();
	}
	char host[256] = "", service[32] = "";
	php_deadline dl = zt_io_deadline(ms);
	int ret = php_io_getnameinfo((struct sockaddr *) &sin, sizeof(sin), NI_NUMERICSERV, host,
			sizeof(host), service, sizeof(service), &dl);

	if (EG(exception)) {
		RETURN_THROWS();
	}
	array_init(return_value);
	add_assoc_long(return_value, "ret", ret);
	add_assoc_string(return_value, "host", host);
	add_assoc_string(return_value, "service", service);
}

ZEND_FUNCTION(zend_test_io_waitpid)
{
	zend_long pid, options, ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_LONG(pid)
		Z_PARAM_LONG(options)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	int status = 0;
	php_deadline dl = zt_io_deadline(ms);
	pid_t ret = php_io_waitpid(NULL, (pid_t) pid, &status, (int) options, &dl);

	zt_io_ret(return_value, ret);
	add_assoc_long(return_value, "exit_code", ret > 0 && WIFEXITED(status) ? WEXITSTATUS(status) : -1);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

ZEND_FUNCTION(zend_test_io_fsync)
{
	zval *zstream;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_RESOURCE(zstream)
	ZEND_PARSE_PARAMETERS_END();

	php_socket_t fd;
	php_stream *stream = zt_io_stream_from_zval(zstream, &fd);
	if (!stream) {
		RETURN_THROWS();
	}
	int ret = php_io_fsync(stream, (int) fd, false);
	zt_io_ret(return_value, ret);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

/* Waits for SIGUSR1, which the helper blocks for the duration of the call */
ZEND_FUNCTION(zend_test_io_sigwait)
{
	zend_long ms;
	const int signo = SIGUSR1;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	php_sigset_t set;
	php_siginfo_t info;
	sigset_t old;

	sigemptyset(&set);
	sigaddset(&set, (int) signo);
	pthread_sigmask(SIG_BLOCK, &set, &old);
	php_deadline dl = zt_io_deadline(ms);
	int ret = php_io_sigwait(NULL, &set, &info, &dl);
	zt_io_ret(return_value, ret);
	pthread_sigmask(SIG_SETMASK, &old, NULL);
	if (EG(exception)) {
		zval_ptr_dtor(return_value);
		ZVAL_NULL(return_value);
		RETURN_THROWS();
	}
}

/* An Any of Poll ops on the streams (all with the same events) and a Timer, as stream_select() builds it */
ZEND_FUNCTION(zend_test_io_any)
{
	HashTable *streams;
	zend_long events, ms;

	ZEND_PARSE_PARAMETERS_START(3, 3)
		Z_PARAM_ARRAY_HT(streams)
		Z_PARAM_LONG(events)
		Z_PARAM_LONG(ms)
	ZEND_PARSE_PARAMETERS_END();

	uint32_t n = zend_hash_num_elements(streams);
	php_io_op *ops = safe_emalloc(n + 1, sizeof(php_io_op), 0);
	php_io_op **ptrs = safe_emalloc(n + 1, sizeof(php_io_op *), 0);
	php_io_op_result *results = safe_emalloc(n + 1, sizeof(php_io_op_result), 0);
	uint32_t m = 0;
	zval *zv;

	ZEND_HASH_FOREACH_VAL(streams, zv) {
		php_socket_t fd;
		php_stream *stream;

		ZVAL_DEREF(zv);
		if (Z_TYPE_P(zv) != IS_RESOURCE || !(stream = zt_io_stream_from_zval(zv, &fd))) {
			efree(results);
			efree(ptrs);
			efree(ops);
			if (!EG(exception)) {
				zend_argument_type_error(1, "must be an array of stream resources");
			}
			RETURN_THROWS();
		}
		php_io_op_poll(&ops[m], NULL, fd, (uint32_t) events, php_io_deadline_infinite());
		ops[m].stream = stream;
		ptrs[m] = &ops[m];
		m++;
	} ZEND_HASH_FOREACH_END();
	php_io_op_timer(&ops[m], zt_io_deadline(ms));
	ptrs[m] = &ops[m];
	m++;

	php_io_op any;
	php_io_op_result any_result;
	php_io_op_any(&any, ptrs, m, results);
	zend_result rc = php_io_run(&any, &any_result);

	if (rc == FAILURE) {
		efree(results);
		efree(ptrs);
		efree(ops);
		RETURN_THROWS();
	}
	array_init(return_value);
	add_assoc_long(return_value, "status", any_result.status);
	zval list;
	array_init(&list);
	for (uint32_t i = 0; i < any.u.any.n_results; i++) {
		zval r;
		array_init(&r);
		add_assoc_long(&r, "index", results[i].index);
		add_assoc_long(&r, "status", results[i].status);
		add_assoc_long(&r, "res", results[i].res);
		add_next_index_zval(&list, &r);
	}
	add_assoc_zval(return_value, "results", &list);
	add_assoc_long(return_value, "timer_index", m - 1);
	efree(results);
	efree(ptrs);
	efree(ops);
}

/* Called from MINIT: the functions and constants of io_hooks.stub.php */
void zend_test_io_hooks_init(void)
{
	zend_register_functions(NULL, ext_functions, NULL, MODULE_PERSISTENT);
}
