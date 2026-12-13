# How this work is split into branches

The FPM worker mode, the scheduler and the blocking-IO hook were written on one
long branch, `fpm-worker-async`. For review and for landing them in pieces they
are kept as topic branches, one per layer, plus one branch that merges all of
them. This page says which branch owns what, how to work on them, and how to
keep them in step.

- `fpm-worker-async` is frozen. It is the archive the topic branches were cut
  from (its tip is `6e2c860ac0`), and it is the reference for "nothing was
  lost": at the time of the split `git diff 6e2c860ac0 fpm-async` was empty
  except for this page and `branch-sync.sh`. Work done on the topic branches
  since then (the finished io-pgsql work, the fixes and tests listed under
  "What was added after the split") shows up in that diff and nowhere else.
- `topic/*` are where every change is made.
- `fpm-async` is the integration branch. It holds only merges of the topic
  branches and two files that exist nowhere else: this page and
  `branch-sync.sh`. Do not commit anything else to it.

All branches start at `a994c624f0` (php-src master when the work began). The
branch `upstream-base` points at it. The local branch `master` of this
repository is an old php-src (2026-10-14, thousands of commits behind) and is not
the base: measure size and diffs against `upstream-base` (`git diff --stat
upstream-base fpm-async`), never against `master`.

## The graph

An arrow means "is merged into": a branch contains everything its parents have.

```
upstream-base (a994c624f0)
  |
  +-- topic/io-hook ----+-- topic/io-streams ----------+
  |                     +-- topic/io-standard --------+
  |                     +-- topic/io-pgsql -----------+
  |                     +-- topic/io-extensions ------+
  |                     |                             |
  +-- topic/request-state                             |
  |         |           |                             |
  |         +-----+-----+                             |
  |               |                                   |
  |       topic/worker-scheduler (io-hook + request-state)
  |               |                                   |
  |               +----------------+------------------+
  |                                |
  |                       topic/fpm-worker
  |                                |
  |                       topic/fpm-threads     (ZTS)
  |                                |
  |                       topic/parallel-compat (ZTS, ext-parallel)
  |
  +-- topic/benchmarks-docs   (docs only; no code, so no parent but upstream-base)

fpm-async = merge of all eleven topic branches
```

| Branch | Parents | Owns |
|---|---|---|
| `topic/io-hook` | upstream-base | The blocking-IO hook: `php_io_wait()` and the helper-thread offload (`main/offload.c`, `php_offload.h`, `php_network.h`, the hook part of `main/network.c`), the zend_test offload helper, the build entries. Docs: `IO-HOOK.md`, the skeleton of `BLOCKING-IO.md`, the hook items of `UPGRADING.INTERNALS`. |
| `topic/request-state` | upstream-base | The request-state registry and request context (`php_request_state_*`, `php_request_context.c`, `php_worker.c`), and the per-request reset and isolation hooks in the extensions and in `main/` and `Zend/`. Must build and work without the IO hook. Docs: `ISOLATION.md` (the registry part) and its generator `isolation-table.php`, `EXTENSION-STATUS.md`. |
| `topic/io-streams` | io-hook | The stream layer under the hook: plain files, sockets, `readfile`/`fpassthru`, bz2 and openssl streams. |
| `topic/io-standard` | io-hook | The standard library and its neighbours under the hook: sleep, process functions and files in `ext/standard`, poll, mysqlnd, sockets, session. |
| `topic/io-pgsql` | io-hook | `ext/pgsql` and `ext/pdo_pgsql` under the hook: connect, reset and cancel (helper thread for the lookup, the hook for the socket), COPY, large objects, large sends, flush loops, client encoding, closing statements, `pg_socket_poll`, and the teardown of a request cut off in the middle of a command. Its tests are `worker-io-pg-*.phpt` (they need a running FPM, so they are run on the branches that merge `fpm-worker`). |
| `topic/io-extensions` | io-hook | Other extensions under the hook (curl, ftp, pdo). |
| `topic/worker-scheduler` | io-hook, request-state | The SAPI-neutral scheduler (`main/php_scheduler.c`) that runs requests side by side. Docs: `REQUEST-CONTEXT.md`, `NAMING.md`. |
| `topic/fpm-worker` | worker-scheduler, io-streams, io-standard, io-extensions, io-pgsql | FPM worker mode and async requests: `fpm_worker.c`, FastCGI changes, `worker.*` settings, the access log and scoreboard for overlapping requests, and every `sapi/fpm/tests/worker-*.phpt` that needs a running FPM, including the `worker-io-*` tests. Docs: `README.md`, `FAQ.md`, `MIGRATING.md`, `THREAT-MODEL.md`, the rest of `BLOCKING-IO.md`, NEWS and UPGRADING entries. |
| `topic/fpm-threads` | fpm-worker | `worker.threads` (ZTS): per-thread requests and scoreboard, the thread pool, `check-zts-statics.php`. Docs: the `## Threads` part of `ISOLATION.md` and the thread parts of `README.md` and `THREAT-MODEL.md`. |
| `topic/parallel-compat` | fpm-threads | Keeping ext-parallel threads off the request's connection (foreign-thread guard in FastCGI and `fpm_main.c`), per-thread `php_io_wait_can_yield()`, the `worker-parallel-*` tests, and the docs on running blocking code in parallel threads (`EXTENSION-AUTHORS.md`, `BLOCKING-IO.md`). |
| `topic/benchmarks-docs` | upstream-base | `BENCHMARKS.md`, `RFC-SPLIT.md`, `RELATION-TO-OTHER-WORK.md`, `SUSPENSION-POINTS.md` and `reactphp-experiment/`. Documents only; it needs no code from any other branch. Its parent is upstream-base rather than the base of the chain because nothing in it builds or tests anything. |

`topic/fpm-worker` merges the io branches because its tests need them: the
`worker-io-*` tests run requests that block in streams, sockets, sleep, DNS and
pgsql, and a worker without the hook would serialize them.

## Where a change goes

1. Find the lowest branch in the graph that owns the files. A change to
   `php_request_context.c` goes to `topic/request-state`, one to `fpm_worker.c`
   to `topic/fpm-worker`, one to `fpm_request.c` for threads to
   `topic/fpm-threads`.
2. Commit it there, with its test if the test can run on that branch. A test
   that needs a running FPM goes in `topic/fpm-worker` or above.
3. Run `sapi/fpm/docs/branch-sync.sh` to merge it into the branches above and
   into `fpm-async`.

A change that spans branches is committed once per branch. Do the lower part
first (build and test it there), then merge it up, then do the upper part:

```sh
git switch topic/io-hook      # the hook gains an argument
# ...edit, build, test, commit
sh sapi/fpm/docs/branch-sync.sh -i   # or: git switch topic/fpm-worker; git merge topic/worker-scheduler
git switch topic/fpm-worker   # the caller passes it
# ...edit, build, test, commit
```

If the two parts cannot be built apart (a rename of a function and all its
callers), put the whole commit in the highest branch it touches, and say in the
message which lower branches it would belong to. Do not put a change in a lower
branch that makes it fail to build or pass its tests without the upper part.

Documentation follows the code it describes. A paragraph about the hook goes
in `IO-HOOK.md` on `topic/io-hook`; a paragraph about worker mode on
`topic/fpm-worker`. A table or list that more than one branch adds rows to
(`BLOCKING-IO.md`, `ISOLATION.md`, `EXTENSION-AUTHORS.md`) is edited on the
branch that adds the row.

## Keeping the branches in step

```sh
sh sapi/fpm/docs/branch-sync.sh -n    # dry run: shows every merge and whether it is clean
sh sapi/fpm/docs/branch-sync.sh       # merges parents into dependents, then all into fpm-async
```

The script walks the branches in dependency order, merges each parent into the
branches that depend on it, then merges every topic branch into `fpm-async`
with `--no-ff`. It needs a clean worktree with no topic branch checked out
elsewhere, and it stops at the first conflict and says which merge it was. Turn
on `git config rerere.enabled true` (the script does) so that a conflict
resolved once is resolved the same way every time it comes back, for example
when the same two topics are merged in a different order. Resolve, commit, and
run the script again.

`-a REF` prints `git diff --stat REF fpm-async` at the end. After a sync,
`git diff --stat <last known good> fpm-async` should show exactly the change you
meant to make.

Never merge `fpm-async` into a topic branch; that would pull every other topic
in. Never rebase a topic branch that others have merged: the merges would be
repeated. To bring a topic up to date with upstream php-src, merge it (the new upstream commit, not the local `master`) into the
lowest topic branches (`io-hook`, `request-state`, `benchmarks-docs`) and sync.

## What was added after the split

Landed on the topic branches (and so in `fpm-async`) after `6e2c860ac0`:

| Branch | Change |
|---|---|
| `topic/io-hook` | the IPv6 probe result of `php_network_getaddresses()` is an atomic (it was a plain static written by every thread); `php_io_wait_claim()` / `php_io_wait_release()` / `php_io_wait_owner()`: an embedder names itself as the owner of the wait hook, and a second owner is refused instead of silently replacing the first (`IO-HOOK.md`, "Who owns a wait"; `io_wait_claim.phpt`) |
| `topic/request-state` | `php_request_context_enter_idle()` / `leave_idle()`; `php_worker_release_superglobals()` also frees `$_SERVER`, repeats and returns bool; tests `request_idle_pair.phpt`, `request_release_superglobals.phpt` (and the conformance test no longer needs intl); `EXTENSION-STATUS.md` corrected (libxml is isolated, no `pgtest.sh`) |
| `topic/io-streams`, `io-standard`, `io-extensions` | helper-thread h_errno, pipe writes without the helper pool, kqueue/event-port backends through the hook, macOS `dns_search`, `PHP_EXEC_NO_SPAWN` fallback, `check-blocking-io.php` with its allow-list |
| `topic/io-pgsql` | the five finished io-pgsql commits (see the table above) and `worker-io-pg-*.phpt` |
| `topic/worker-scheduler` | `REQUEST-CONTEXT.md`: an UNSET scope is fatal at module start in every build; `php_scheduler.c` does not build on Windows; the scheduler claims the wait hook (does not start when another owner holds it) |
| `topic/fpm-worker` | the watchdog that ends a child hung in the end of the script after a terminated request; tests `worker-io-pipe-write-pool.phpt`, `worker-async-standard-state.phpt`, `worker-async-terminate-once`, `-pm-dynamic`, `-pm-ondemand`, `-fcgi-malformed`; the boot baseline is recorded before the first request can give way (`worker-async-baseline-burst.phpt`: a burst at pool start no longer starts a request without the script's autoloaders); `worker-async-hook-owner.phpt` and `worker-async-userland-fiber.phpt`; BLOCKING-IO.md marks the curl, TLS and ftp rows as untested in worker mode |
| `topic/fpm-threads` | pool ini in extension threads, the `php_network_getaddresses` TSAN suppression removed, `check-zts-statics.php` accounts for the owner name of the wait hook (`php_io_wait_owner_name`) and the statics of the request-state extensions (it scans them once request-state is merged: run it on `fpm-threads` or above) |
| `topic/parallel-compat` | seven more ext-parallel tests; `worker-parallel-terminate-wedge.phpt` is no longer XFAIL |
| `topic/benchmarks-docs` | `RELATION-TO-OTHER-WORK.md`, `SUSPENSION-POINTS.md` (userland Fibers and the GC destructor wait checked), `ECOSYSTEM-COMPATIBILITY.md` (Revolt, Amp, ReactPHP, Symfony Runtime and the hook owner rule) |

## Lessons from keeping the branches in step

- **Merge into `fpm-async` from the leaves.** `topic/parallel-compat` contains
  `fpm-threads`, `fpm-worker` and everything below. Merging the topics one by
  one in dependency order hit the same conflicts in `BLOCKING-IO.md` and
  `EXTENSION-AUTHORS.md` at nearly every merge; merging `parallel-compat` first
  conflicted once (`BLOCKING-IO.md`), and the other topics were then already in.
  `branch-sync.sh` walks the topics leaves first for this reason.
- **Resolve a shared table once, on the lowest branch that meets the conflict.**
  `BLOCKING-IO.md`, `EXTENSION-AUTHORS.md` and `EXTENSION-STATUS.md` are edited by
  several topics. Keep both sides; where two rows describe the same call (the
  `pg_*` row), take the row of the branch that owns the code (`io-pgsql`). Number
  sections in the order of the dependency chain (`EXTENSION-AUTHORS.md` is 1 and 2,
  the scope section, 3 wait, 4 the blocking-IO check, 5 threads) and fix the
  cross references in the same commit.
- **Do not merge a parent twice.** A merge that left a topic one parent behind
  (a conflict that was committed in the wrong worktree) was undone with
  `git reset --hard` to the topic's tip before the merge, which is safe while
  nothing is pushed; rerere keeps the resolution.
- **A handoff patch belongs to the branch that owns the file.** Apply it there,
  with its test, then merge downstream. A change that removes a workaround
  elsewhere (a TSAN suppression, an XFAIL) is a second commit on the branch that
  owns the workaround, made after the merge that brings the fix in.
- **Count things after the last merge.** Numbers in docs (how many
  `worker-*.phpt` there are) are checked on the tip of `fpm-async`, not on a
  topic.
- **Check the result against the topics, not against `master`.** The invariant is
  that `fpm-async` differs from the union of the topic branches only in
  `BRANCHES.md` and `branch-sync.sh`; test it with
  `git merge-tree --write-tree` of the leaf branches and `git diff` of the two
  trees.

## Running a branch's tests

Each branch builds and passes its own tests; the branches below `fpm-worker`
have no test of their own beyond the existing suites, because everything that
needs FPM is in `fpm-worker`.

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
| io-hook, io-streams, io-standard, io-pgsql, io-extensions, request-state, worker-scheduler | the suites of the code they touch: `ext/zend_test/tests`, `ext/standard/tests/{streams,network,general_functions,file,strings}`, `ext/zlib/tests`, `ext/bz2/tests`, plus `ext/zend_test/tests/request_state_*.phpt` and `request_idle_pair.phpt`, `request_release_superglobals.phpt` for request-state |
| fpm-worker | `sapi/fpm/tests/worker-*.phpt` (NTS) |
| fpm-threads | the same, in a ZTS build (adds the `worker-threads-*` tests) |
| parallel-compat | the same, in a ZTS build with ext-parallel: build `parallel.so` against it and set `TEST_FPM_EXTENSION_DIR` to its directory, or the nine `worker-parallel-*` tests skip |
| fpm-async | all of the above, then `php sapi/fpm/tests/check-zts-statics.php` and `php -d extension=zend_test sapi/fpm/docs/isolation-table.php --check` |

The FPM tests listen on ports counted up from 9000 (`tester.inc`), so two test
runs at once on one machine need different bases.
