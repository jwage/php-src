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
   | Author: Rasmus Lerdorf <rasmus@lerdorf.on.ca>                        |
   +----------------------------------------------------------------------+
*/

#ifndef EXEC_H
#define EXEC_H

PHP_MINIT_FUNCTION(proc_open);
PHP_MINIT_FUNCTION(exec);

PHPAPI zend_string *php_escape_shell_cmd(const zend_string *unescaped_cmd);
PHPAPI zend_string *php_escape_shell_arg(const zend_string *unescaped_arg);
PHPAPI int php_exec(int type, const char *cmd, zval *array, zval *return_value);

/* Without posix_spawn_file_actions_addchdir() (glibc < 2.29, old BSDs and macOS) the
 * exec family and mail() start their command with popen(), and with an IO wait
 * handler the exit wait of pclose() holds a helper thread. -DPHP_EXEC_NO_SPAWN forces
 * that path on a system that has the call, to test it. */
#if !defined(PHP_WIN32) && !defined(PHP_EXEC_NO_SPAWN) && (defined(HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR_NP) || defined(HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR))
# define PHP_EXEC_SPAWN 1
/* popen() with the process id, see proc_open.c */
int php_spawn_shell_pipe(const char *cmd, bool child_reads, pid_t *pid, int *parent_fd);
#endif

#endif /* EXEC_H */
