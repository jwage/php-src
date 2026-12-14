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

#ifndef PHP_WIN32
/* A child that no request waits for any more (a request that is torn down, or a wait that
 * was cancelled, while its command runs and the process lives on) is handed over: it is
 * reaped once it has exited, so that it does not stay a zombie. The list is process wide
 * and holds only process ids; reaping is waitpid(WNOHANG) and happens in this call and in
 * php_waitpid_reap_orphans(), which the waits of the exec family, mail() and proc_close()
 * call first. A child that is not ours (a forked process does not wait for its parent's
 * children) is dropped. */
PHPAPI void php_waitpid_orphan(pid_t pid);
PHPAPI void php_waitpid_reap_orphans(void);
#endif

/* The exec family and mail() start their command so that the process id is known, and
 * wait for it with a WaitPid operation, when an IO provider is installed: pclose() has no
 * operation of its own. Without a provider they use popen() as ever. */
#if !defined(PHP_WIN32) && defined(PHP_CAN_SUPPORT_PROC_OPEN)
# define PHP_EXEC_SPAWN 1
/* popen() with the process id, see proc_open.c. -DPHP_EXEC_NO_SPAWN forces the fork() variant
 * on a system that has posix_spawn_file_actions_addchdir(), to test it. */
int php_spawn_shell_pipe(const char *cmd, bool child_reads, pid_t *pid, int *parent_fd);

/* A child of php_spawn_shell_pipe() is a resource of the request: a request that is torn
 * down while it reads, writes or waits (the unwind of a cancelled operation, a timeout)
 * still lets go of it, handing the child to php_waitpid_orphan() when it was not waited
 * for. php_exec_child_wait() waits for it (a WaitPid operation with a provider) and
 * releases it: returns 0 with the wait status, -1 when waiting failed or was cancelled. */
zend_resource *php_exec_child_register(pid_t pid);
void php_exec_child_release(zend_resource *child);
int php_exec_child_wait(zend_resource *child, int *status);
#endif

#endif /* EXEC_H */
