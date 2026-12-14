/* This is a generated file, edit io_hooks.stub.php instead.
 * Stub hash: 2382dbb09ad0e60953bad52b566556b2eeb0d410 */

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_install, 0, 0, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, flags, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_uninstall, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_io_provider_active arginfo_zend_test_io_provider_uninstall

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_answer, 0, 2, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, operation, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, answer, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, result, IS_LONG, 0, "0")
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, error, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_stats, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_reset, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_provider_announce_shutdown, 0, 0, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, announce, _IS_BOOL, 0, "true")
ZEND_END_ARG_INFO()

#define arginfo_zend_test_io_provider_in_other_thread arginfo_zend_test_io_provider_stats

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_sleep, 0, 1, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, milliseconds, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_poll, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_INFO(0, stream)
	ZEND_ARG_TYPE_INFO(0, events, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_read, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_INFO(0, stream)
	ZEND_ARG_TYPE_INFO(0, length, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_io_recv arginfo_zend_test_io_read

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_write, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_INFO(0, stream)
	ZEND_ARG_TYPE_INFO(0, data, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_io_send arginfo_zend_test_io_write

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_accept, 0, 2, IS_ARRAY, 0)
	ZEND_ARG_INFO(0, stream)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_connect, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, address, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, port, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_getaddrinfo, 0, 2, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, node, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_getnameinfo, 0, 2, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, address, IS_STRING, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_waitpid, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, pid, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, options, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_fsync, 0, 1, IS_ARRAY, 0)
	ZEND_ARG_INFO(0, stream)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_sigwait, 0, 1, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_io_any, 0, 3, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, streams, IS_ARRAY, 0)
	ZEND_ARG_TYPE_INFO(0, events, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, timeout, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(zend_test_io_provider_install);
ZEND_FUNCTION(zend_test_io_provider_uninstall);
ZEND_FUNCTION(zend_test_io_provider_active);
ZEND_FUNCTION(zend_test_io_provider_answer);
ZEND_FUNCTION(zend_test_io_provider_stats);
ZEND_FUNCTION(zend_test_io_provider_reset);
ZEND_FUNCTION(zend_test_io_provider_announce_shutdown);
ZEND_FUNCTION(zend_test_io_provider_in_other_thread);
ZEND_FUNCTION(zend_test_io_sleep);
ZEND_FUNCTION(zend_test_io_poll);
ZEND_FUNCTION(zend_test_io_read);
ZEND_FUNCTION(zend_test_io_recv);
ZEND_FUNCTION(zend_test_io_write);
ZEND_FUNCTION(zend_test_io_send);
ZEND_FUNCTION(zend_test_io_accept);
ZEND_FUNCTION(zend_test_io_connect);
ZEND_FUNCTION(zend_test_io_getaddrinfo);
ZEND_FUNCTION(zend_test_io_getnameinfo);
ZEND_FUNCTION(zend_test_io_waitpid);
ZEND_FUNCTION(zend_test_io_fsync);
ZEND_FUNCTION(zend_test_io_sigwait);
ZEND_FUNCTION(zend_test_io_any);

static const zend_function_entry ext_functions[] = {
	ZEND_FE(zend_test_io_provider_install, arginfo_zend_test_io_provider_install)
	ZEND_FE(zend_test_io_provider_uninstall, arginfo_zend_test_io_provider_uninstall)
	ZEND_FE(zend_test_io_provider_active, arginfo_zend_test_io_provider_active)
	ZEND_FE(zend_test_io_provider_answer, arginfo_zend_test_io_provider_answer)
	ZEND_FE(zend_test_io_provider_stats, arginfo_zend_test_io_provider_stats)
	ZEND_FE(zend_test_io_provider_reset, arginfo_zend_test_io_provider_reset)
	ZEND_FE(zend_test_io_provider_announce_shutdown, arginfo_zend_test_io_provider_announce_shutdown)
	ZEND_FE(zend_test_io_provider_in_other_thread, arginfo_zend_test_io_provider_in_other_thread)
	ZEND_FE(zend_test_io_sleep, arginfo_zend_test_io_sleep)
	ZEND_FE(zend_test_io_poll, arginfo_zend_test_io_poll)
	ZEND_FE(zend_test_io_read, arginfo_zend_test_io_read)
	ZEND_FE(zend_test_io_recv, arginfo_zend_test_io_recv)
	ZEND_FE(zend_test_io_write, arginfo_zend_test_io_write)
	ZEND_FE(zend_test_io_send, arginfo_zend_test_io_send)
	ZEND_FE(zend_test_io_accept, arginfo_zend_test_io_accept)
	ZEND_FE(zend_test_io_connect, arginfo_zend_test_io_connect)
	ZEND_FE(zend_test_io_getaddrinfo, arginfo_zend_test_io_getaddrinfo)
	ZEND_FE(zend_test_io_getnameinfo, arginfo_zend_test_io_getnameinfo)
	ZEND_FE(zend_test_io_waitpid, arginfo_zend_test_io_waitpid)
	ZEND_FE(zend_test_io_fsync, arginfo_zend_test_io_fsync)
	ZEND_FE(zend_test_io_sigwait, arginfo_zend_test_io_sigwait)
	ZEND_FE(zend_test_io_any, arginfo_zend_test_io_any)
	ZEND_FE_END
};
