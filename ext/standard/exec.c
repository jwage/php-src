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
   | Author: Rasmus Lerdorf <rasmus@php.net>                              |
   |         Ilia Alshanetsky <iliaa@php.net>                             |
   +----------------------------------------------------------------------+
 */

#include <stdio.h>
#include "php.h"
#include <ctype.h>
#include "php_string.h"
#include "ext/standard/file.h"
#include "basic_functions.h"
#include "exec.h"
#include "SAPI.h"
#include "main/php_io.h"

#ifdef HAVE_SYS_WAIT_H
#include <sys/wait.h>
#endif

#include <signal.h>

#ifdef HAVE_SYS_TYPES_H
#include <sys/types.h>
#endif
#ifdef HAVE_SYS_STAT_H
#include <sys/stat.h>
#endif
#ifdef HAVE_FCNTL_H
#include <fcntl.h>
#endif

#ifdef HAVE_UNISTD_H
#include <unistd.h>
#endif

#include <limits.h>

#ifdef PHP_WIN32
# include "win32/nice.h"
#else
# include <pthread.h>
#endif

static size_t cmd_max_len;
#ifdef PHP_EXEC_SPAWN
static int le_exec_child;
static void php_exec_child_dtor(zend_resource *rsrc);
#endif

/* {{{ PHP_MINIT_FUNCTION(exec) */
PHP_MINIT_FUNCTION(exec)
{
#ifdef _SC_ARG_MAX
	cmd_max_len = sysconf(_SC_ARG_MAX);
	if ((size_t)-1 == cmd_max_len) {
#ifdef _POSIX_ARG_MAX
		cmd_max_len = _POSIX_ARG_MAX;
#else
		cmd_max_len = 4096;
#endif
	}
#elif defined(ARG_MAX)
	cmd_max_len = ARG_MAX;
#elif defined(PHP_WIN32)
	/* Executed commands will run through cmd.exe. As long as it's the case,
		it's just the constant limit.*/
	cmd_max_len = 8192;
#else
	/* This is just an arbitrary value for the fallback case. */
	cmd_max_len = 4096;
#endif

#ifdef PHP_EXEC_SPAWN
	le_exec_child = zend_register_list_destructors_ex(php_exec_child_dtor, NULL, "exec child", module_number);
#endif

	return SUCCESS;
}
/* }}} */


#ifndef PHP_WIN32
/* Children that no request waits for any more. Process wide, because the process lives on
 * (a worker) when the request that started the command is gone, and a thread other than the
 * one that handed the child over may be the one that sees it exit. */
static pthread_mutex_t php_orphan_mutex = PTHREAD_MUTEX_INITIALIZER;
static pid_t *php_orphans = NULL;
static size_t php_orphan_count = 0, php_orphan_capacity = 0;
static pthread_once_t php_orphan_atfork_once = PTHREAD_ONCE_INIT;

/* The caller holds php_orphan_mutex. */
static void php_orphans_reap_locked(void)
{
	size_t kept = 0;

	for (size_t i = 0; i < php_orphan_count; i++) {
		pid_t ret;

		do {
			ret = waitpid(php_orphans[i], NULL, WNOHANG);
		} while (ret < 0 && errno == EINTR);
		/* 0: still running; anything else: reaped, or not a child of ours (ECHILD) */
		if (ret == 0) {
			php_orphans[kept++] = php_orphans[i];
		}
	}
	php_orphan_count = kept;
}

/* A fork() while another thread holds the lock would leave it locked in the child for good,
 * so the parent holds it around the fork. The children of the parent are not the child's to
 * wait for. */
static void php_orphan_before_fork(void)
{
	pthread_mutex_lock(&php_orphan_mutex);
}

static void php_orphan_after_fork_parent(void)
{
	pthread_mutex_unlock(&php_orphan_mutex);
}

static void php_orphan_after_fork_child(void)
{
	php_orphan_count = 0;
	pthread_mutex_unlock(&php_orphan_mutex);
}

static void php_orphan_register_atfork(void)
{
	pthread_atfork(php_orphan_before_fork, php_orphan_after_fork_parent, php_orphan_after_fork_child);
}

PHPAPI void php_waitpid_orphan(pid_t pid)
{
	pthread_once(&php_orphan_atfork_once, php_orphan_register_atfork);
	pthread_mutex_lock(&php_orphan_mutex);
	if (php_orphan_count == php_orphan_capacity) {
		size_t capacity = php_orphan_capacity ? php_orphan_capacity * 2 : 8;
		pid_t *orphans = realloc(php_orphans, capacity * sizeof(*orphans));

		if (!orphans) {
			/* nothing to keep it in: this is the last resort, and it is not blocked for
			 * longer than the child lives */
			pthread_mutex_unlock(&php_orphan_mutex);
			while (waitpid(pid, NULL, 0) < 0 && errno == EINTR) {}
			return;
		}
		php_orphans = orphans;
		php_orphan_capacity = capacity;
	}
	php_orphans[php_orphan_count++] = pid;
	php_orphans_reap_locked();
	pthread_mutex_unlock(&php_orphan_mutex);
}

PHPAPI void php_waitpid_reap_orphans(void)
{
	/* a thread that is busy with the list reaps for everyone */
	if (pthread_mutex_trylock(&php_orphan_mutex) == 0) {
		if (php_orphan_count > 0) {
			php_orphans_reap_locked();
		}
		pthread_mutex_unlock(&php_orphan_mutex);
	}
}
#endif

#ifdef PHP_EXEC_SPAWN
/* The process id of a command started with php_spawn_shell_pipe(), as a resource of the
 * request. The pipe to the command is a stream (a resource too), and the resource list is
 * destroyed in reverse order of creation, so the child is let go of last. */
typedef struct {
	pid_t pid; /* 0 once it has been waited for */
} php_exec_child;

static void php_exec_child_dtor(zend_resource *rsrc)
{
	php_exec_child *child = rsrc->ptr;

	if (child->pid > 0) {
		php_waitpid_orphan(child->pid);
	}
	efree(child);
}

zend_resource *php_exec_child_register(pid_t pid)
{
	php_exec_child *child = emalloc(sizeof(*child));

	child->pid = pid;
	return zend_register_resource(child, le_exec_child);
}

/* Lets go of the child without waiting: it is handed to the reaper */
void php_exec_child_release(zend_resource *res)
{
	zend_list_delete(res);
}

int php_exec_child_wait(zend_resource *res, int *status)
{
	php_exec_child *child = res->ptr;
	php_deadline dl;
	pid_t ret;

	php_waitpid_reap_orphans();
	php_deadline_init_infinite(&dl);
	do {
		ret = php_io_waitpid(NULL, child->pid, status, 0, &dl);
	} while (ret < 0 && errno == EINTR && !EG(exception));
	if (ret > 0 || (ret < 0 && errno == ECHILD)) {
		/* reaped (or gone): there is nothing left for the destructor to hand over */
		child->pid = 0;
	}
	/* a cancelled wait leaves the child to the destructor, which hands it over */
	zend_list_delete(res);
	return ret < 0 ? -1 : 0;
}
#endif

/* A command's output as a stream. With an IO provider the command is started so that its
 * process id is known and waiting for it is a WaitPid operation (*child, to wait for with
 * php_exec_close()); otherwise, or where that is not possible, with popen() as ever.
 * NULL when it could not be started. */
static php_stream *php_exec_open(const char *cmd, const char *mode, zend_resource **child)
{
	FILE *fp;

	*child = NULL;
#ifdef PHP_EXEC_SPAWN
	if (php_io_hooks_active()) {
		pid_t pid;
		int fd;

		if (php_spawn_shell_pipe(cmd, false, &pid, &fd) != 0) {
			return NULL;
		}
		*child = php_exec_child_register(pid);
		php_stream *stream = php_stream_fopen_from_fd(fd, "rb", NULL);
		if (!stream) {
			int status;

			close(fd);
			php_exec_child_wait(*child, &status);
			*child = NULL;
		}
		return stream;
	}
#endif
	fp = VCWD_POPEN(cmd, mode);
	if (!fp) {
		return NULL;
	}
	return php_stream_fopen_from_pipe(fp, "rb");
}

/* Closes the stream and returns the exit code of the command: what pclose() gives, or for a
 * command started by php_exec_open() with a child what it is waited for with. A pending
 * exception (the cancellation of an operation on the way) is not waited through: the child
 * is let go of and the call fails. */
static int php_exec_close(php_stream *stream, zend_resource *child)
{
	int ret = php_stream_close(stream);

#ifndef PHP_EXEC_SPAWN
	(void) child;
#endif

#ifdef PHP_EXEC_SPAWN
	if (child) {
		int status;

		if (EG(exception)) {
			php_exec_child_release(child);
			return -1;
		}
		if (php_exec_child_wait(child, &status) < 0) {
			return -1;
		}
		ret = WIFEXITED(status) ? WEXITSTATUS(status) : status;
	}
#endif
	return ret;
}

static size_t strip_trailing_whitespace(char *buf, size_t bufl) {
	size_t l = bufl;
	while (l-- > 0 && isspace((unsigned char)buf[l]));
	if (l != (bufl - 1)) {
		bufl = l + 1;
		buf[bufl] = '\0';
	}
	return bufl;
}

static size_t handle_line(int type, zval *array, char *buf, size_t bufl) {
	if (type == 1) {
		PHPWRITE(buf, bufl);
		if (php_output_get_level() < 1) {
			sapi_flush();
		}
	} else if (type == 2) {
		bufl = strip_trailing_whitespace(buf, bufl);
		add_next_index_stringl(array, buf, bufl);
	}
	return bufl;
}

/* {{{ php_exec
 * If type==0, only last line of output is returned (exec)
 * If type==1, all lines will be printed and last lined returned (system)
 * If type==2, all lines will be saved to given array (exec with &$array)
 * If type==3, output will be printed binary, no lines will be saved or returned (passthru)
 *
 */
PHPAPI int php_exec(int type, const char *cmd, zval *array, zval *return_value)
{
	zend_resource *child;
	char *buf;
	int pclose_return;
	char *b, *d=NULL;
	php_stream *stream;
	size_t buflen, bufl = 0;
#if PHP_SIGCHILD
	void (*sig_handler)(int) = signal(SIGCHLD, SIG_DFL);
#endif

#ifdef PHP_WIN32
	stream = php_exec_open(cmd, "rb", &child);
#else
	stream = php_exec_open(cmd, "r", &child);
#endif
	if (!stream) {
		php_error_docref(NULL, E_WARNING, "Unable to fork [%s]", cmd);
		goto err;
	}

	buf = (char *) emalloc(EXEC_INPUT_BUF);
	buflen = EXEC_INPUT_BUF;

	if (type != 3) {
		b = buf;

		while (php_stream_get_line(stream, b, EXEC_INPUT_BUF, &bufl)) {
			/* no new line found, let's read some more */
			if (b[bufl - 1] != '\n' && !php_stream_eof(stream)) {
				if (buflen < (bufl + (b - buf) + EXEC_INPUT_BUF)) {
					bufl += b - buf;
					buflen = bufl + EXEC_INPUT_BUF;
					buf = erealloc(buf, buflen);
					b = buf + bufl;
				} else {
					bufl += b - buf;
					b = buf + bufl;
				}
				continue;
			} else if (b != buf) {
				bufl += b - buf;
			}

			bufl = handle_line(type, array, buf, bufl);
			b = buf;
		}
		if (bufl) {
			if (buf != b) {
				/* Process remaining output */
				bufl = handle_line(type, array, buf, bufl);
			}

			/* Return last line from the shell command */
			bufl = strip_trailing_whitespace(buf, bufl);
			RETVAL_STRINGL(buf, bufl);
		} else { /* should return NULL, but for BC we return "" */
			RETVAL_EMPTY_STRING();
		}
	} else {
		ssize_t read;
		while ((read = php_stream_read(stream, buf, EXEC_INPUT_BUF)) > 0) {
			PHPWRITE(buf, read);
		}
	}

	pclose_return = php_exec_close(stream, child);
	efree(buf);

done:
#if PHP_SIGCHILD
	if (sig_handler) {
		signal(SIGCHLD, sig_handler);
	}
#endif
	if (d) {
		efree(d);
	}
	return pclose_return;
err:
	pclose_return = -1;
	RETVAL_FALSE;
	goto done;
}
/* }}} */

static void php_exec_ex(INTERNAL_FUNCTION_PARAMETERS, int mode) /* {{{ */
{
	zend_string *cmd;
	zval *ret_code=NULL, *ret_array=NULL;
	int ret;

	ZEND_PARSE_PARAMETERS_START(1, (mode ? 2 : 3))
		Z_PARAM_PATH_STR(cmd)
		Z_PARAM_OPTIONAL
		if (!mode) {
			Z_PARAM_ZVAL(ret_array)
		}
		Z_PARAM_ZVAL(ret_code)
	ZEND_PARSE_PARAMETERS_END();

	if (UNEXPECTED(!ZSTR_LEN(cmd))) {
		zend_argument_must_not_be_empty_error(1);
		RETURN_THROWS();
	}

	if (!ret_array) {
		ret = php_exec(mode, ZSTR_VAL(cmd), NULL, return_value);
	} else {
		if (Z_TYPE_P(Z_REFVAL_P(ret_array)) == IS_ARRAY) {
			ZVAL_DEREF(ret_array);
			SEPARATE_ARRAY(ret_array);
		} else {
			ret_array = zend_try_array_init(ret_array);
			if (!ret_array) {
				RETURN_THROWS();
			}
		}

		ret = php_exec(2, ZSTR_VAL(cmd), ret_array, return_value);
	}
	if (ret_code) {
		ZEND_TRY_ASSIGN_REF_LONG(ret_code, ret);
	}
}
/* }}} */

/* {{{ Execute an external program */
PHP_FUNCTION(exec)
{
	php_exec_ex(INTERNAL_FUNCTION_PARAM_PASSTHRU, 0);
}
/* }}} */

/* {{{ Execute an external program and display output */
PHP_FUNCTION(system)
{
	php_exec_ex(INTERNAL_FUNCTION_PARAM_PASSTHRU, 1);
}
/* }}} */

/* {{{ Execute an external program and display raw output */
PHP_FUNCTION(passthru)
{
	php_exec_ex(INTERNAL_FUNCTION_PARAM_PASSTHRU, 3);
}
/* }}} */

/* {{{ php_escape_shell_cmd
   Escape all chars that could possibly be used to
   break out of a shell command

   This function returns an owned zend_string, remember to release it when done.

   *NOT* safe for binary strings
*/
PHPAPI zend_string *php_escape_shell_cmd(const zend_string *unescaped_cmd)
{
	size_t x, y;
	zend_string *cmd;
#ifndef PHP_WIN32
	const char *p = NULL;
#endif

	ZEND_ASSERT(!zend_str_has_nul_byte(unescaped_cmd) && "Must be a binary safe string");
	size_t l = ZSTR_LEN(unescaped_cmd);
	const char *str = ZSTR_VAL(unescaped_cmd);

	uint64_t estimate = (2 * (uint64_t)l) + 1;

	/* max command line length - two single quotes - \0 byte length */
	if (l > cmd_max_len - 2 - 1) {
		zend_value_error("Command exceeds the allowed length of %zu bytes", cmd_max_len);
		return ZSTR_EMPTY_ALLOC();
	}

	cmd = zend_string_safe_alloc(2, l, 0, 0);

	for (x = 0, y = 0; x < l; x++) {
		int mb_len = php_mblen(str + x, (l - x));

		/* skip non-valid multibyte characters */
		if (mb_len < 0) {
			continue;
		} else if (mb_len > 1) {
			memcpy(ZSTR_VAL(cmd) + y, str + x, mb_len);
			y += mb_len;
			x += mb_len - 1;
			continue;
		}

		switch (str[x]) {
#ifndef PHP_WIN32
			case '"':
			case '\'':
				if (!p && (p = memchr(str + x + 1, str[x], l - x - 1))) {
					/* noop */
				} else if (p && *p == str[x]) {
					p = NULL;
				} else {
					ZSTR_VAL(cmd)[y++] = '\\';
				}
				ZSTR_VAL(cmd)[y++] = str[x];
				break;
#else
			/* % is Windows specific for environmental variables, ^%PATH% will
				output PATH while ^%PATH^% will not. escapeshellcmd->val will escape all % and !.
			*/
			case '%':
			case '!':
			case '"':
			case '\'':
#endif
			case '#': /* This is character-set independent */
			case '&':
			case ';':
			case '`':
			case '|':
			case '*':
			case '?':
			case '~':
			case '<':
			case '>':
			case '^':
			case '(':
			case ')':
			case '[':
			case ']':
			case '{':
			case '}':
			case '$':
			case '\\':
			case '\x0A': /* excluding these two */
			case '\xFF':
#ifdef PHP_WIN32
				ZSTR_VAL(cmd)[y++] = '^';
#else
				ZSTR_VAL(cmd)[y++] = '\\';
#endif
				ZEND_FALLTHROUGH;
			default:
				ZSTR_VAL(cmd)[y++] = str[x];

		}
	}
	ZSTR_VAL(cmd)[y] = '\0';

	if (y > cmd_max_len + 1) {
		zend_value_error("Escaped command exceeds the allowed length of %zu bytes", cmd_max_len);
		zend_string_release_ex(cmd, 0);
		return ZSTR_EMPTY_ALLOC();
	}

	if ((estimate - y) > 4096) {
		/* realloc if the estimate was way overill
		 * Arbitrary cutoff point of 4096 */
		cmd = zend_string_truncate(cmd, y, 0);
	}

	ZSTR_LEN(cmd) = y;

	return cmd;
}
/* }}} */

/* {{{ php_escape_shell_arg */
PHPAPI zend_string *php_escape_shell_arg(const zend_string *unescaped_arg)
{
	size_t x, y = 0;
	zend_string *cmd;

	ZEND_ASSERT(!zend_str_has_nul_byte(unescaped_arg) && "Must be a binary safe string");
	size_t l = ZSTR_LEN(unescaped_arg);
	const char *str = ZSTR_VAL(unescaped_arg);

	uint64_t estimate = (4 * (uint64_t)l) + 3;

	/* max command line length - two single quotes - \0 byte length */
	if (l > cmd_max_len - 2 - 1) {
		zend_value_error("Argument exceeds the allowed length of %zu bytes", cmd_max_len);
		return ZSTR_EMPTY_ALLOC();
	}

	cmd = zend_string_safe_alloc(4, l, 2, 0); /* worst case */

#ifdef PHP_WIN32
	ZSTR_VAL(cmd)[y++] = '"';
#else
	ZSTR_VAL(cmd)[y++] = '\'';
#endif

	for (x = 0; x < l; x++) {
		int mb_len = php_mblen(str + x, (l - x));

		/* skip non-valid multibyte characters */
		if (mb_len < 0) {
			continue;
		} else if (mb_len > 1) {
			memcpy(ZSTR_VAL(cmd) + y, str + x, mb_len);
			y += mb_len;
			x += mb_len - 1;
			continue;
		}

		switch (str[x]) {
#ifdef PHP_WIN32
		case '"':
		case '%':
		case '!':
			ZSTR_VAL(cmd)[y++] = ' ';
			break;
#else
		case '\'':
			ZSTR_VAL(cmd)[y++] = '\'';
			ZSTR_VAL(cmd)[y++] = '\\';
			ZSTR_VAL(cmd)[y++] = '\'';
#endif
			ZEND_FALLTHROUGH;
		default:
			ZSTR_VAL(cmd)[y++] = str[x];
		}
	}
#ifdef PHP_WIN32
	if (y > 0 && '\\' == ZSTR_VAL(cmd)[y - 1]) {
		int k = 0, n = y - 1;
		for (; n >= 0 && '\\' == ZSTR_VAL(cmd)[n]; n--, k++);
		if (k % 2) {
			ZSTR_VAL(cmd)[y++] = '\\';
		}
	}

	ZSTR_VAL(cmd)[y++] = '"';
#else
	ZSTR_VAL(cmd)[y++] = '\'';
#endif
	ZSTR_VAL(cmd)[y] = '\0';

	if (y > cmd_max_len + 1) {
		zend_value_error("Escaped argument exceeds the allowed length of %zu bytes", cmd_max_len);
		zend_string_release_ex(cmd, 0);
		return ZSTR_EMPTY_ALLOC();
	}

	if ((estimate - y) > 4096) {
		/* realloc if the estimate was way overill
		 * Arbitrary cutoff point of 4096 */
		cmd = zend_string_truncate(cmd, y, 0);
	}
	ZSTR_LEN(cmd) = y;
	return cmd;
}
/* }}} */

/* {{{ Escape shell metacharacters */
PHP_FUNCTION(escapeshellcmd)
{
	zend_string *command;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_PATH_STR(command)
	ZEND_PARSE_PARAMETERS_END();

	if (ZSTR_LEN(command)) {
		RETVAL_STR(php_escape_shell_cmd(command));
	} else {
		RETVAL_EMPTY_STRING();
	}
}
/* }}} */

/* {{{ Quote and escape an argument for use in a shell command */
PHP_FUNCTION(escapeshellarg)
{
	zend_string *argument;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_PATH_STR(argument)
	ZEND_PARSE_PARAMETERS_END();

	RETVAL_STR(php_escape_shell_arg(argument));
}
/* }}} */

/* {{{ Execute command via shell and return complete output as string */
PHP_FUNCTION(shell_exec)
{
	char *command;
	size_t command_len;
	zend_string *ret;
	php_stream *stream;
	zend_resource *child;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_PATH(command, command_len)
	ZEND_PARSE_PARAMETERS_END();

	if (!command_len) {
		zend_argument_must_not_be_empty_error(1);
		RETURN_THROWS();
	}

#ifdef PHP_WIN32
	stream = php_exec_open(command, "rt", &child);
#else
	stream = php_exec_open(command, "r", &child);
#endif
	if (!stream) {
		php_error_docref(NULL, E_WARNING, "Unable to execute '%s'", command);
		RETURN_FALSE;
	}

	ret = php_stream_copy_to_mem(stream, PHP_STREAM_COPY_ALL, 0);
	php_exec_close(stream, child);

	if (ret && ZSTR_LEN(ret) > 0) {
		RETVAL_STR(ret);
	}
}
/* }}} */

#ifdef HAVE_NICE
/* {{{ Change the priority of the current process */
PHP_FUNCTION(proc_nice)
{
	zend_long pri;

	ZEND_PARSE_PARAMETERS_START(1, 1)
		Z_PARAM_LONG(pri)
	ZEND_PARSE_PARAMETERS_END();

	errno = 0;
	php_ignore_value(nice(pri));
	if (errno) {
#ifdef PHP_WIN32
		char *err = php_win_err();
		php_error_docref(NULL, E_WARNING, "%s", err);
		php_win_err_free(err);
#else
		php_error_docref(NULL, E_WARNING, "Only a super user may attempt to increase the priority of a process");
#endif
		RETURN_FALSE;
	}

	RETURN_TRUE;
}
/* }}} */
#endif
