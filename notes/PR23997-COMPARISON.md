# What this work lifts, adapts and adds relative to PR 23997

A factual mapping, rewritten 2026-12-14 (the earlier text compared an own IO hook with the pull
request before the work was rebuilt on its API; that comparison is obsolete). Nothing here
judges the pull request or its author. "The PR" is php/php-src pull request 23997 at the pinned
head `4c3a94e12d4c15cd58dc298048e04abd841c8f90` (a draft; read 2026-12-13, not re-read since).
"Ours" is `topic/io-hook` (the lifted core), `topic/io-additions` (the additions layer) and the
call-site branches of `BRANCHES.md`. Base of ours: `a994c624f0`.

Tags: **[code]** read in source at the commit named, **[unverified]** inferred or not re-checked.
Per-file results below come from `git diff 4c3a94e12d fork/topic/io-hook -- <file>`; to repeat
them, fetch the PR head and run the same command.

What is not known and not claimed: whether the PR will change before it is merged, whether its
author wants this work in any form, what its tests and CI do on our call sites. No contact has
been made.

## 1. Lifted unchanged

Byte-identical to the pin on `topic/io-hook` [code]:

- `Zend/zend_hrtime.h`
- `main/php_deadline.h` (absolute `zend_hrtime` deadlines; infinite is `-1`, non-blocking is `0`)
- `main/io/php_io_pipe.c`, `main/io/php_io_queue_poll.c`
- `main/poll/php_poll_internal.h`, `poll_backend_epoll.c`, `poll_backend_eventport.c`,
  `poll_backend_poll.c`, `poll_backend_wsapoll.c`, `poll_core.c`, `poll_source.c`

## 2. Lifted with small changes

| File | Difference from the pin [code] (lines added/removed) |
|---|---|
| `main/php_io_hooks.h` (+22/-1) | the typed operations, provider struct and wrappers are the PR's; ours adds a contract comment (no behaviour change without a provider; no `zend_bailout()` across `run()`; provider per thread and per request) and a comment on the fork hook; wording that named the Ring now says "provider" |
| `main/io/php_io_hooks.c` (+14/-9) | the one `HAVE_IOR` call into the Ring after `fork()` is removed; `php_io_waitpid()` asks `waitpid(WNOHANG)` once when no process source can be opened; comment wording as above |
| `main/php_io.h` (+0/-1) | the include of the Ring header is removed |
| `main/php_streams.h` (+19/-11) | stream flags renumbered to make room (`IN_USE` 0x2000, `NO_IO_REGISTRATION` 0x4000, `READ_LOST` 0x8000, `NO_IO_HOOKS` 0x10000) |
| `ext/standard/io_poll.c` (+248/-1,557), `io_poll.h` (+4/-38) | a minimal weak-handle implementation; the PR's file is larger |
| `main/poll/poll_backend_kqueue.c` (+16/-12), `poll_handle.c` (+30), `main/php_poll.h` (+10) | small differences in the poll layer; not reviewed line by line |
| `main/streams/streams.c` (+116/-55) | the stream-side parts the lifted core needs; not compared line by line |
| `ext/standard/basic_functions.c`, `ext/standard/file.h`, `configure.ac`, `win32/build/config.w32`, `ext/zend_test/*` | build and test wiring; `ext/zend_test/io_hooks.c` and its tests are ours |

## 3. Not lifted

- the userland `Io\Hooks` API (`ext/standard/io_hooks.*`),
- the Ring and its external library (`io_ring.*`, `php_io_ring.*`),
- `main/io/php_io_pipe_windows.c`,
- the PR's curl socket weak-handle stubs and `flock_compat.c`,
- the `*_stream` variants in `main/php_network.h`,
- the PR's roughly 79 tests under `ext/standard/tests/streams/hooks`, which drive the API from
  userland hooks. Ours test through a C test provider (`ext/zend_test/io_hooks.c`,
  `io_additions.c`).

Files the PR changes that ours leaves as in the base: `ext/hash`, `ext/xmlreader`, `ext/xmlwriter`,
`ext/mysqli` (`mysqli_api.c`, `mysqli_nonapi.c`), `ext/pcntl/pcntl.c`, `win32/select.c`
[code: no diff against `upstream-base`].

Size on `topic/io-hook` against the base: 42 files, +6,724/-62. The PR: 264 files, +27,263
(`gh pr view`, as read 2026-12-13).

## 4. Behavioural choices that differ from the PR's call sites

| Point | The PR | Ours | Basis |
|---|---|---|---|
| Descriptors made non-blocking | its call sites may make a descriptor non-blocking to use the provider | the core makes none; with no provider a converted site behaves as before | header contract of `main/php_io_hooks.h`; `*_no_provider.phpt` tests; `UPSTREAM-SYNC.md` |
| Cancellation | an exception from the provider | the same; the wrapper returns failure with `ECANCELED`, and the contract forbids `zend_bailout()` | `main/php_io_hooks.h` |
| Provider lifetime | not recorded here | per thread and per request; cleared at request shutdown | `php_io_hooks_request_shutdown()` |
| A second provider | not recorded here | a second `php_io_hooks_register()` is refused | `php_io_hooks_register()` |
| curl | the PR's engine | lifted onto our core (`curl_multi_socket_action()` plus one Any operation); `curl_exec()` unchanged without a provider | `topic/io-curl` |
| `Io\Poll\Context::wait()` | its own wait | through the provider where the thread can yield, on `topic/fpm-worker` | commit af7184f3f0; the decision is not settled in the docs (`UPSTREAM-SYNC.md`) |

## 5. Added by ours

### 5.1 The additions layer (`topic/io-additions`, 30 files, +1,976/-2 over `topic/io-hook`)

No struct or function of the lifted core changes [code].

- `php_io_hooks_ext_register()`, `_unregister()`, `php_io_hooks_ext_ops` (a `can_yield` callback, an
  `owner` label, `ext_flags`), in `main/php_io_hooks_ext.h` and `main/io/php_io_hooks_ext.c`.
- `php_io_can_yield()`, `php_io_hooks_owner()`, `php_io_failed_by_exception()`.
- The helper-thread pool (`main/php_offload.h`, `main/offload.c`): `php_offload_run()`,
  `php_offload_run_copy()` with an abandon callback, `php_flock_yielding()`,
  `php_waitpid_yielding()`, `php_offload_set_max_threads()`.
- The persistent-connection rule where `php_io_can_yield()` is true (`pfsockopen`,
  `STREAM_CLIENT_PERSISTENT`, PDO persistent, `pg_pconnect`).
- Tests: `ext/zend_test/tests/io_additions/*.phpt` (11 files), `io_policies/persistent_sockets.phpt`,
  `ext/pdo_sqlite/tests/pdo_persistent_can_yield.phpt`.

### 5.2 Call sites written on the API

Per branch in `BRANCHES.md`: streams and TLS, files and sessions, `ext/sockets`, name resolution,
processes and mail, sleep and select, ftp, curl, pgsql. Where the PR converts the same functions, ours
are written separately against our core and are not a copy of its call sites [unverified for each
function].

### 5.3 Above the IO layer (not related to the PR)

The request state registry, the scheduler (the first in-tree provider), FPM worker and async mode,
`worker.threads` and the ext-parallel fix: pieces 2 to 6 of `rfc/00-submission-plan.md`.

## 6. What the PR contains that is not in this mapping

The PR also carries the companion RFC work (`poll_api_additions`, `io_ring`) and the userland
hooks [as the earlier reading recorded; not re-read]. Nothing in ours depends on them.

## 7. Verification limits

- The pin was read on 2026-12-13 and has not been re-read; the PR may have moved.
- The byte-identical list in section 1 is the result of a diff run once, on 2026-12-13/14.
- Section 2's poll-layer and `streams.c` rows were not read line by line.
- Nothing was built or run against the PR's own test suite.
- Which of the PR's call sites correspond to ours was not checked function by function.
