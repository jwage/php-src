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

#ifndef FPM_WORKER_H
#define FPM_WORKER_H 1

/* fastcgi.h has to be included first, it has no include guard */
#include "zend_types.h"

/* True while a worker mode child runs PHP code that is not tied to a client
 * request: while the worker script boots and between two requests. */
extern ZEND_EXT_TLS bool fpm_worker_idle;

/* Serves requests with the pool's worker script until the child has to exit. */
void fpm_worker_run(fcgi_request *request, const char *script, int max_requests);

#ifdef ZTS
/* worker.threads > 1: starts the PHP threads, each of which serves requests with its
 * own copy of the worker script, and returns once all of them have ended. */
void fpm_worker_run_threads(int listen_fd, const char *script, int max_requests);
#endif

/* Implemented in fpm_main.c */
fcgi_request *fpm_main_init_request(int listen_fd);
void fpm_main_init_request_info(fcgi_request *request);
void fpm_main_close_request_body(void);
/* The descriptor of the request body file (REQUEST_BODY_FILE) of the running
 * request: put another in, get the one that was. */
int fpm_main_swap_request_body_fd(int fd);
void fpm_main_apply_error_header(void);

#endif
