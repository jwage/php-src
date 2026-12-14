# How this work is split into branches

Layout of 2026-12-14. The IO part of this work was rebuilt on the API of
php/php-src pull request 23997 (typed IO operations, `php_io_run()`, a provider that
can park a wait) instead of a hook API of our own. This page says which branch owns
what, which pull request on the fork shows it, how the branches depend on each other,
and what is left of the earlier layout. All state below was read from the fork on
2026-12-14 (tips will move; use `git rev-parse` rather than the hashes here).

Facts:

- Base: `upstream-base` = php-src `a994c624f0` (master when the work began). Measure
  sizes with a three-dot diff against it (`git diff --shortstat upstream-base...fpm-async`),
  never against the fork's old `master`.
- The core of the API is lifted from pull request 23997 at the pinned commit
  `4c3a94e12d4c15cd58dc298048e04abd841c8f90`, names and signatures unchanged
  (see `UPSTREAM-SYNC.md`). Our additions sit in a separate layer and touch no struct or
  function of the lifted core.
- With no provider installed every converted call site behaves as before. We do not
  copy the pull request's change of making descriptors non-blocking without a provider.
- A wait that is cut short fails with `ECANCELED` and an uncatchable unwind exception
  pending; there is no `zend_bailout()` across the API.

## The graph

An arrow means "is based on". Each pull request is based on what it builds on, so its diff
shows only its own change.

```
upstream-base (a994c624f0)
  |
  +-- topic/io-hook (#1, lifted core)
         |
         +-- topic/io-additions (#14) --+-- topic/io-files (#15)
         |                              +-- topic/io-pgsql (#5)
         +-- topic/io-streams (#3)
         +-- topic/io-sockets (#16)
         +-- topic/io-dns (#17)
         +-- topic/io-process (#18)
         +-- topic/io-time-select (#19)
         +-- topic/io-ftp (#20)
         +-- topic/io-curl (#21)
                  |   (all nine call-site branches, files and pgsql included)
                  v
            topic/io-all   merge of the IO branches; for CI and as a base, not reviewed
                  |
            topic/request-state (#2) -> topic/worker-scheduler (#7) -> topic/fpm-worker (#8)
                  -> topic/fpm-threads (#9, ZTS) -> topic/parallel-compat (#10, ZTS + ext-parallel)

fpm-async (#12) = the combined tree; same tree as topic/parallel-compat; for CI only
notes (#13)    = this branch: notes, RFC drafts, tools; do not merge
```

## What each branch owns

| Branch | PR | Based on | Owns |
|---|---|---|---|
| `topic/io-hook` | 1 | upstream-base | The lifted core of 23997: `php_io_op`, `php_io_run()`, the provider (`php_io_hooks`), absolute deadlines (`php_deadline`), the wrappers (`php_io_poll`, `php_io_recv`, ...), stream freeze flags, the C test provider in `ext/zend_test/io_hooks.c`. One fix on top: `php_io_waitpid()` on an already collected child ends at once (`waitpid_gone.phpt`). The userland `Io\Hooks` API and the Ring are not lifted. Stream flag values were renumbered because the pin's collide with filter flags in this tree. |
| `topic/io-additions` | 14 | io-hook | `php_io_hooks_ext_register()` / `unregister()`, `php_io_can_yield()`, `php_io_hooks_owner()`, `php_io_failed_by_exception()`; the helper-thread pool (`php_offload_run()`, `php_offload_run_copy()`, `php_flock_yielding()`, `php_waitpid_yielding()`); the rule that persistent connections are not shared where a request can suspend (the `PHP_IO_HOOKS_EXT_F_PERSISTENT` flag is reserved and refused); its harness in `ext/zend_test/io_additions.c`. |
| `topic/io-streams` | 3 | io-hook | Pipes and FIFOs, stream sockets (`xp_socket`), the `php_network` waits, OpenSSL handshake and data waits (every wait result is checked). |
| `topic/io-files` | 15 | io-additions | Slow reads of regular files and device writes offloaded to the pool, `flock()`, the session files handler (lock and GC). |
| `topic/io-sockets` | 16 | io-hook | `ext/sockets`: accept, connect, read, write, `socket_sendmsg()`, `socket_recvmsg()`, host names of IPv6 addresses. |
| `topic/io-dns` | 17 | io-hook | `php_network_getaddresses()`, `php_network_gethostbyname()`, `gethostbyaddr()`; the IPv6 probe result becomes an atomic; one optional commit reports the resolver error of a failed `gethostbyname_r()` in `h_errno`. |
| `topic/io-process` | 18 | io-hook | The exec family and `proc_close()` (WaitPid), `mail()` (stream and WaitPid operations), the reaper for orphaned children. |
| `topic/io-time-select` | 19 | io-hook | Sleep functions (Timer), `php_select_yielding()`, `stream_select()`, `socket_select()`, `mysqli_poll()`. |
| `topic/io-ftp` | 20 | io-hook | `ext/ftp` Poll waits. |
| `topic/io-curl` | 21 | io-hook | `curl_exec()` and `curl_multi_select()`: the engine of 23997 is lifted and built on this tree's core; `curl_exec()` is unchanged without a provider. |
| `topic/io-pgsql` | 5 | io-additions | `pgsql` and `pdo_pgsql`: non-blocking connect, query, cancel and COPY waits where the request can yield; PDO `ATTR_PERSISTENT` returns false where the provider can yield. |
| `topic/io-all` | none | the nine call-site branches | Merge only. |
| `topic/request-state` | 2 | io-all | The request-state registry (`php_request_state_*`, `php_request_context.c`, `php_worker.c`) and the per-extension entries. |
| `topic/worker-scheduler` | 7 | request-state | `main/php_scheduler.{c,h}`: the SAPI-neutral fiber scheduler. It registers as an IO provider per thread through `php_io_hooks_ext_register()`. |
| `topic/fpm-worker` | 8 | worker-scheduler | FPM worker mode and async worker mode (`worker.script`, `worker.concurrency`), FastCGI changes, scoreboard, access log, the `worker-*.phpt` tests. |
| `topic/fpm-threads` | 9 | fpm-worker | `worker.threads` (ZTS). |
| `topic/parallel-compat` | 10 | fpm-threads | Pool settings inside threads that an extension starts, the foreign-thread output guard, the `worker-parallel-*` tests. |
| `fpm-async` | 12 | everything | Same tree as `topic/parallel-compat`. CI vehicle. |
| `notes` | 13 | upstream-base | This directory. |

Pull requests 4 and 6 were closed; their content is in the call-site pull requests above.

## What is left of the earlier layout

The earlier design (our own hook, `php_io_wait()` with a `poll()`-shaped handler, claimed
by name) is kept, unchanged, on these branches of the fork and nowhere else:

| Branch | Tip (2026-12-14) |
|---|---|
| `archive/own-hook-io-hook` | `32f54f99d41` |
| `archive/own-hook-io-streams` | `b79f2ed6bdf` |
| `archive/own-hook-io-standard` | `e1893f7199f` |
| `archive/own-hook-io-extensions` | `debfb1cac49` |
| `archive/own-hook-io-pgsql` | `c301627eff8` |

`topic/io-standard` and `topic/io-extensions` still exist on the fork and point at the same
commits as their `archive/` twins; they are not part of the current stack. Also still on
the fork: `fpm-worker-async` (the original single long branch), `topic/benchmarks-docs`
(its documents now live in this directory), and `review/*` base refs. None of these is
maintained.

The documents in `rfc/` and `rfc-material/` were rewritten on 2026-12-14 for this layout. The
IO draft is `rfc/01-io-hooks.md` (renamed from `01-io-wait-hook.md`). `README.md` lists what
still carries earlier names.

## Keeping the branches in step

`branch-sync.sh` was written for the earlier layout. Its branch table was updated to the
layout above on 2026-12-14; `branch-sync.sh -v` lists the branches and their parents. It
has not been run against this layout (neither `-n` nor a real run), so check a dry run first.
It merges parents into dependents in dependency order and then merges every branch into
`fpm-async`, stops at the first conflict, and needs a clean worktree.

Rules that carried over:

- A change goes in the lowest branch that owns the file. A change that spans branches is
  committed once per branch, lower part first (build and test it there), then merged up.
  If the parts cannot be built apart, the whole commit goes in the highest branch it touches.
- Never merge `fpm-async` into a topic branch. Never rebase a branch others have merged.
- Documentation follows the code it describes.
- Numbers in docs are counted on the tip of `fpm-async`, not on a topic branch.
- A fix to lifted code is a separate, labelled commit on `topic/io-hook`; the lift commit
  itself stays untouched so the diff against the pin stays readable.

Known state of the history: `topic/request-state` carries about 80 commits (review fixes and
merges) that have not been squashed; any squash is another force-push of the stack.

## Size

Measured on 2026-12-14 with `git diff --numstat upstream-base...fpm-async`: 421 files,
42,976 lines added, 499 removed. By kind: `sapi/fpm/` tests 151 files, 12,867 added;
`sapi/fpm/` other files 19, 2,762 added; tests outside `sapi/fpm/` 120 files, 7,275 added;
code outside `sapi/fpm/` 131 files, 20,072 added, 451 removed. `topic/io-all` alone
(the IO layer): 152 files, 17,857 added, 400 removed. The body of pull request 12 gives
"262 files, about 23,700 insertions"; that does not match this measurement and is stale.

## Running a branch's tests

```sh
git worktree add ../php-topic topic/fpm-worker && cd ../php-topic
./buildconf --force
./configure --enable-debug --enable-fpm --enable-zend-test --enable-sockets --enable-ftp \
  --enable-mbstring --enable-intl --enable-soap --enable-pcntl --with-openssl --with-curl \
  --with-zlib --with-bz2 --with-gettext --with-tidy --with-pgsql --with-pdo-pgsql \
  --with-mysqli=mysqlnd --with-pdo-mysql=mysqlnd   # add --enable-zts for fpm-threads and parallel-compat
make -j3
make test TESTS="sapi/fpm/tests/worker-*.phpt"
```

| Branch | What to run |
|---|---|
| io-hook, io-additions | `ext/zend_test/tests` (the `io_hooks/` and the additions tests) |
| call-site branches | their own phpt files, `ext/zend_test/tests`, and the suites of the code they touch (`ext/standard/tests/{streams,file,general_functions,network}`, `ext/sockets`, `ext/session`, `ext/ftp`, `ext/curl`, `ext/pgsql` and `ext/pdo_pgsql` with a PostgreSQL server) |
| request-state | `ext/zend_test/tests/request_state_*.phpt` and the suites of the touched extensions |
| worker-scheduler, fpm-worker | `sapi/fpm/tests/worker-*.phpt` (NTS) |
| fpm-threads | the same in a ZTS build (adds `worker-threads-*`) |
| parallel-compat | the same in a ZTS build with ext-parallel: build `parallel.so` against it and set `TEST_FPM_EXTENSION_DIR`, or the `worker-parallel-*` tests skip |

The FPM tests listen on ports counted up from 9000 (`tester.inc`), so two test runs at once
on one machine need different bases. Results of the last runs are in `REVIEW-DEFERRED.md`.
