/* This is a generated file, edit io_additions.stub.php instead.
 * Stub hash: 02f96e4d846ecfa6c72e472b15c2434a236b5e38 */

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_provider_install, 0, 0, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, options, IS_ARRAY, 0, "[]")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_provider_uninstall, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_set_yield, 0, 1, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, yield, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_cancel_once, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_stats, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_ioa_can_yield arginfo_zend_test_ioa_provider_uninstall

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_ioa_owner, 0, 0, IS_STRING, 1)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_ioa_register_persistent arginfo_zend_test_ioa_provider_uninstall

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_offload_sleep, 0, 1, _IS_BOOL, 0)
	ZEND_ARG_TYPE_INFO(0, milliseconds, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_offload_sleep_copy arginfo_zend_test_offload_sleep

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_offload_occupy, 0, 2, IS_VOID, 0)
	ZEND_ARG_TYPE_INFO(0, threads, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, milliseconds, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_offload_abandoned, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

#define arginfo_zend_test_offload_flock_blocked arginfo_zend_test_ioa_cancel_once

#define arginfo_zend_test_offload_flock_wait arginfo_zend_test_offload_sleep

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zend_test_offload_waitpid, 0, 1, IS_LONG, 0)
	ZEND_ARG_TYPE_INFO(0, milliseconds, IS_LONG, 0)
ZEND_END_ARG_INFO()

static ZEND_FUNCTION(zend_test_ioa_provider_install);
static ZEND_FUNCTION(zend_test_ioa_provider_uninstall);
static ZEND_FUNCTION(zend_test_ioa_set_yield);
static ZEND_FUNCTION(zend_test_ioa_cancel_once);
static ZEND_FUNCTION(zend_test_ioa_stats);
static ZEND_FUNCTION(zend_test_ioa_can_yield);
static ZEND_FUNCTION(zend_test_ioa_owner);
static ZEND_FUNCTION(zend_test_ioa_register_persistent);
static ZEND_FUNCTION(zend_test_offload_sleep);
static ZEND_FUNCTION(zend_test_offload_sleep_copy);
static ZEND_FUNCTION(zend_test_offload_occupy);
static ZEND_FUNCTION(zend_test_offload_abandoned);
static ZEND_FUNCTION(zend_test_offload_flock_blocked);
static ZEND_FUNCTION(zend_test_offload_flock_wait);
static ZEND_FUNCTION(zend_test_offload_waitpid);

static const zend_function_entry ext_functions[] = {
	ZEND_FE(zend_test_ioa_provider_install, arginfo_zend_test_ioa_provider_install)
	ZEND_FE(zend_test_ioa_provider_uninstall, arginfo_zend_test_ioa_provider_uninstall)
	ZEND_FE(zend_test_ioa_set_yield, arginfo_zend_test_ioa_set_yield)
	ZEND_FE(zend_test_ioa_cancel_once, arginfo_zend_test_ioa_cancel_once)
	ZEND_FE(zend_test_ioa_stats, arginfo_zend_test_ioa_stats)
	ZEND_FE(zend_test_ioa_can_yield, arginfo_zend_test_ioa_can_yield)
	ZEND_FE(zend_test_ioa_owner, arginfo_zend_test_ioa_owner)
	ZEND_FE(zend_test_ioa_register_persistent, arginfo_zend_test_ioa_register_persistent)
	ZEND_FE(zend_test_offload_sleep, arginfo_zend_test_offload_sleep)
	ZEND_FE(zend_test_offload_sleep_copy, arginfo_zend_test_offload_sleep_copy)
	ZEND_FE(zend_test_offload_occupy, arginfo_zend_test_offload_occupy)
	ZEND_FE(zend_test_offload_abandoned, arginfo_zend_test_offload_abandoned)
	ZEND_FE(zend_test_offload_flock_blocked, arginfo_zend_test_offload_flock_blocked)
	ZEND_FE(zend_test_offload_flock_wait, arginfo_zend_test_offload_flock_wait)
	ZEND_FE(zend_test_offload_waitpid, arginfo_zend_test_offload_waitpid)
	ZEND_FE_END
};
