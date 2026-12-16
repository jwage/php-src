<?php

/**
 * @generate-function-entries
 * @generate-class-entries static
 * @undocumentable
 */

/* Harness for the additions to the IO hooks (main/php_io_hooks_ext.h, main/php_offload.h), kept apart
 * from io_hooks.stub.php, which belongs to the API of the PR. It has its own provider, registered
 * through php_io_hooks_ext_register(), that really waits (poll, timer) and can be told to wake early,
 * to fail, to refuse to yield or to cancel the next wait with the unwind exception. */

/**
 * Installs the additions' provider. Options: yield (bool, default true: what its can_yield says),
 * early_ms (int: a wait on a descriptor answers Timeout every so many milliseconds, before the
 * deadline, a wakeup), fail_poll (bool: a wait on a descriptor completes with an error).
 * False when a provider is installed.
 */
function zend_test_ioa_provider_install(array $options = []): bool {}

function zend_test_ioa_provider_uninstall(): bool {}

/** Changes what the provider's can_yield answers */
function zend_test_ioa_set_yield(bool $yield): void {}

/** The next wait of the provider (a descriptor or a timer) fails after a short while, once, with the unwind exception */
function zend_test_ioa_cancel_once(): void {}

/** Returns array{polls: int, timers: int} The waits the provider has performed since it was installed */
function zend_test_ioa_stats(): array {}

function zend_test_ioa_can_yield(): bool {}

function zend_test_ioa_owner(): ?string {}

/** Whether php_io_hooks_ext_register() accepts the reserved persistent flag (it does not) */
function zend_test_ioa_register_persistent(): bool {}

/** Waits the given time inside php_offload_run(), as a blocking system call would. True when it ran on another thread. */
function zend_test_offload_sleep(int $milliseconds): bool {}

/** Like zend_test_offload_sleep(), through php_offload_run_copy() */
function zend_test_offload_sleep_copy(int $milliseconds): bool {}

/** Occupies the helper threads: starts jobs and abandons them (needs a provider whose next waits can be cancelled) */
function zend_test_offload_occupy(int $threads, int $milliseconds): void {}

/** How many abandoned php_offload_run_copy() jobs have been cleaned up */
function zend_test_offload_abandoned(): int {}

/** php_flock_yielding() on a lock that is never granted: it fails with the exception of the cancelled wait */
function zend_test_offload_flock_blocked(): void {}

/** php_flock_yielding() on a lock another description holds for the given time, then granted: true when it was granted after the wait */
function zend_test_offload_flock_wait(int $milliseconds): bool {}

/** php_waitpid_yielding() on a child that exits after the given time: its exit code, or -1 */
function zend_test_offload_waitpid(int $milliseconds): int {}
