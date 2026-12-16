/*
   +----------------------------------------------------------------------+
   | Copyright (c) The PHP Group                                          |
   +----------------------------------------------------------------------+
   | This source file is subject to version 3.01 of the PHP license,      |
   | that is bundled with this package in the file LICENSE, and is        |
   | available through the world-wide-web at the following url:           |
   | https://www.php.net/license/3_01.txt                                 |
   | If you did not receive a copy of the PHP license and are unable to   |
   | obtain it through the world-wide-web, please send a note to          |
   | license@php.net so we can mail you a copy immediately.                |
   +----------------------------------------------------------------------+
   | Authors: Edmond <EdmondDantes@users.noreply.github.com>              |
   |          Jakub Zelenka <bukka@php.net>                               |
   +----------------------------------------------------------------------+
*/

/* Windows: what a provider needs to know of a pipe (PHP_IO_OP_F_PIPE). The overlapped named
 * pipes proc_open() makes for it come with the overlapped-pipe stream. An
 * anonymous pipe takes no overlapped I/O, so a provider could perform nothing on it and a read of
 * a child's output blocked the thread; a named pipe made as libuv makes it has an overlapped
 * parent end, which a completion port completes, and a synchronous child end. */

#include "php.h"
#include "php_io_hooks.h"
#include "ext/standard/file.h"
#include "php_io_internal.h"
#include <io.h>
#include <fcntl.h>

#ifdef PHP_WIN32

/* PHP_IO_OVERLAPPED_PIPES=1 in the environment makes every proc_open() pipe overlapped, hooks or
 * not: the test suite run that decides whether that becomes the default (as for files, see
 * plain_wrapper.c) */
static bool php_io_pipe_forced(void)
{
	static int forced = -1;
	if (forced < 0) {
		const char *env = getenv("PHP_IO_OVERLAPPED_PIPES");
		forced = env != NULL && *env != '\0' && *env != '0';
	}
	return forced == 1;
}

/* The rule files follow: overlapped when a provider is installed at the time the pipe is made,
 * since a pipe made before set_hooks() is as good as one a script without hooks reads, and plain
 * otherwise. Any provider: a Read or Write op on a pipe is handed over whatever its data flags, and
 * one that answers Unsupported leaves the wait to the thread, which is what a plain pipe costs. */
PHPAPI bool php_io_pipe_wanted(void)
{
	return php_io_pipe_forced() || FG(io_hooks) != NULL;
}

/* Bytes the pipe holds now; *eof at the other end's close */
PHPAPI bool php_io_pipe_peek(int fd, DWORD *avail, bool *eof)
{
	*avail = 0;
	*eof = false;
	const HANDLE h = (HANDLE) _get_osfhandle(fd);
	if (h == INVALID_HANDLE_VALUE) {
		_set_errno(EBADF);
		return false;
	}

	if (PeekNamedPipe(h, NULL, 0, NULL, avail, NULL)) {
		return true;
	}

	const DWORD err = GetLastError();
	if (err == ERROR_BROKEN_PIPE) {
		*eof = true;
		return true;
	}

	/* ERROR_ACCESS_DENIED: fd is the write end */
	_set_errno(err == ERROR_ACCESS_DENIED ? EBADF : EIO);
	return false;
}

PHPAPI bool php_io_pipe_readable(int fd)
{
	DWORD avail;
	bool eof;
	return !php_io_pipe_peek(fd, &avail, &eof) || eof || avail > 0;
}

#endif /* PHP_WIN32 */
