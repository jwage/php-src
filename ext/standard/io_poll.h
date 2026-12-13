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
   | Author: Jakub Zelenka <bukka@php.net>                                |
   +----------------------------------------------------------------------+
*/

#ifndef PHP_IO_POLL_H
#define PHP_IO_POLL_H

#include "php_streams.h"

BEGIN_EXTERN_C()

PHPAPI void php_io_poll_stream_notify_close(php_stream *stream);

/* The stream's StreamPollWeakHandle (the identity a provider sees as php_io_op.handle), created
 * on the first call and kept by the stream: borrowed. expose is accepted for the signature of
 * php/php-src#23997 and only recorded in the handle's flags. */
PHPAPI zend_object *php_stream_get_poll_handle(php_stream *stream, bool expose);
/* Called from php_stream_free() while the descriptor is still open */
PHPAPI void php_stream_poll_weak_handle_notify(zend_object *handle_obj);

END_EXTERN_C()

#endif /* PHP_IO_POLL_H */
