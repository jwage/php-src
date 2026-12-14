<?php

/**
 * @generate-function-entries
 * @undocumentable
 */


/* A C provider for the IO hooks and helpers that run one operation through the core.
 * Events are PHP_POLL_READ 1, WRITE 2, ERROR 4, HUP 8; capability flags are PHP_IO_HOOKS_F_FILES 1,
 * DIRECT_DATA 2, DIRECT_ACCEPT 4 (checked against the core in io_hooks.c).
 * Operation names: poll, timer, read, write, recv, send, accept, connect, getaddrinfo,
 * getnameinfo, fsync, waitpid, sigwait, any. Answers: unsupported (the default), done, ready,
 * timeout, interrupted, cancelled, throw, data, fake. A timeout in milliseconds: negative
 * waits for ever, 0 only checks. */

/** Installs the provider; false when another one is installed. Resets what it recorded. */
function zend_test_io_provider_install(int $flags = 0): bool {}

function zend_test_io_provider_uninstall(): bool {}

/** Whether any provider is installed in this thread */
function zend_test_io_provider_active(): bool {}

function zend_test_io_provider_answer(string $operation, string $answer, int $result = 0, int $error = 0): void {}

/** @return array{calls: array<string, int>, last: array<string, array>, log: list<string>, dtor_calls: int} */
function zend_test_io_provider_stats(): array {}

function zend_test_io_provider_reset(): void {}

/** The provider prints a line when the core calls its dtor */
function zend_test_io_provider_announce_shutdown(bool $announce = true): void {}

/** @return array{zts: bool, active?: bool, provider_state?: bool} */
function zend_test_io_provider_in_other_thread(): array {}

/** @return array{interrupted: bool, elapsed_ms: int} */
function zend_test_io_sleep(int $milliseconds): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string, elapsed_ms: int}
 */
function zend_test_io_poll($stream, int $events, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string, data?: string}
 */
function zend_test_io_read($stream, int $length, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string, data?: string}
 */
function zend_test_io_recv($stream, int $length, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string}
 */
function zend_test_io_write($stream, string $data, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string}
 */
function zend_test_io_send($stream, string $data, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string}
 */
function zend_test_io_accept($stream, int $timeout): array {}

/** @return array{ret: int, errno: int, errno_name: string} */
function zend_test_io_connect(string $address, int $port, int $timeout): array {}

/** @return array{ret: int, addresses: list<string>} */
function zend_test_io_getaddrinfo(string $node, int $timeout): array {}

/** @return array{ret: int, host: string, service: string} */
function zend_test_io_getnameinfo(string $address, int $timeout): array {}

/** @return array{ret: int, errno: int, errno_name: string, exit_code: int} */
function zend_test_io_waitpid(int $pid, int $options, int $timeout): array {}

/**
 * @param resource $stream
 * @return array{ret: int, errno: int, errno_name: string}
 */
function zend_test_io_fsync($stream): array {}

/** @return array{ret: int, errno: int, errno_name: string} */
/** Waits for SIGUSR1 */
function zend_test_io_sigwait(int $timeout): array {}

/**
 * An Any of Poll operations on the streams and a Timer
 * @param array $streams
 * @return array{status: int, results: list<array{index: int, status: int, res: int}>, timer_index: int}
 */
function zend_test_io_any(array $streams, int $events, int $timeout): array {}
