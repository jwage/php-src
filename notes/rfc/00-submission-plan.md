# Submission plan

DRAFT, 2026-12-13. Nothing here has been posted or sent. All contact text is a draft for
the author to edit and send himself. Roles are used instead of names.

Tags as in the other files: **[verified: where]**, **[code]**, **[test]**, **PENDING**.

## Order and dependencies

| # | Piece | Branch | Depends on | Form | Draft |
|---|---|---|---|---|---|
| 1 | IO wait hook and helper pool, call sites | io-hook, io-streams, io-standard, io-extensions, io-pgsql | none | PR plus internals post (RFC if asked) | `01-io-wait-hook.md` |
| 2 | Request state registry, worker lifecycle | request-state | none (independent of 1) | RFC (PR text also given) | `02-request-state-registry.md` |
| 3 | SAPI-neutral scheduler | worker-scheduler | 1, 2 | not alone: section of 4, or with a zend_test consumer | `03-worker-scheduler.md` |
| 4 | FPM worker mode and async worker mode | fpm-worker | 1, 2, 3 | RFC | `04-fpm-worker-mode.md` |
| 5 | `worker.threads` | fpm-threads | 4 | RFC, own vote | `05-fpm-threads.md` |
| 6 | Foreign-thread fix and tests | parallel-compat | 5 | commit in 5 plus a php-src-runnable test | `06-parallel-compat.md` |

Pieces 1 and 2 can go in either order or in parallel; post 1 first because it is the least
visible and is the base of the rest. Each later piece quotes the earlier ones as merged or
as under discussion, never as given.

## Decisions needed from the author before anything is posted

1. Real name, email and wiki account for the RFC author line (the RFC process requires a
   wiki account and karma [verified: wiki.php.net RFC how-to, as read for `RFC-LESSONS.md`]).
2. Whether piece 1 is posted as a PR first or as an RFC first.
3. Whether piece 3 is folded into 4 (recommended) or gets a zend_test consumer.
4. Whether piece 6 is folded into 5 (recommended).
5. Whether to name the in-progress upstream work in the posts (see "Contacts").
6. Timing: not between about 20 December and 6 January; discussion of at least two weeks
   before a vote.

## Before each piece

### All pieces
- Rebase or merge on current upstream master; re-run the full relevant suites; keep logs.
- Re-verify every **[verified]** claim against its source on the day of posting; update dates.
- Check the PHP version targeted (master's version at the time) and the PHP release schedule
  for feature freeze [verified: wiki.php.net release process page, to be re-read].
- `git diff --check`, no references to files that are not in the tree, no personal names.
- Remove the **PENDING** markers only by filling in measured numbers with their logs.

### Piece 1
- Benchmark the unused path (`Zend/bench.php`, `micro_bench.php`, one framework page; NTS and
  ZTS; alternating runs). Needed for the "no change" claim.
- Write the two missing tests: `php_offload_run()` and curl with an early-returning handler.
- CI of the series alone (branches in order); at least Linux NTS/ZTS, ASAN if possible.
- Build on macOS and a BSD if available; Windows build of the stubs.
- Decide `struct pollfd` against `php_poll_*` signature.
- Private contact (draft below) with the owner of the Polling API and the author of the
  Scheduler ABI PR, before posting.

### Piece 2
- Unused-path benchmark; per-switch cost measurement.
- List which entries need `ZEND_TLS` boot state under ZTS (only `spl` checked).
- Module API number question (see 02) answered.
- Maintainer heads-up for the ~27 extensions, sent as one message listing the entries.

### Piece 3 / 4
- Re-run the benchmark table on a quiet machine with a script that is committed somewhere
  reproducible; add hello-world and CPU-bound rows.
- Explain or fix the opcache-restart test flakiness (3 to 7% under load).
- Search public code for an existing `php_worker_handle_request` symbol.
- Re-read the early-bootstrap FPM pull request and write the answer to its concerns.
- Locate the sanitizer and fuzzing reports, or drop the claim (the draft already does).
- Test matrix with commonly used extensions (xdebug, newrelic, pcov), or state "untested".
- FPM maintainer heads-up before the RFC (see draft below).

### Piece 5
- A CPU-bound benchmark of threads against processes; TSAN re-run on the branch alone.
- Decide the vote form (separate RFC or secondary vote).

### Piece 6
- A test that does not need ext-parallel; TSAN shutdown failure diagnosed or documented.

## Contacts (drafts, never sent)

Contact is private and only about the shape, not to ask for votes. The drafts are text for
the author to edit; the recipients' roles are given, names are not.

**To the author of the Scheduler ABI RFC / PR (role: engine-level scheduler proposer)**

> Hi, I have been working on a separate set of changes in the same area and would like to
> avoid surprising you. I plan to propose (1) an IO wait hook, a function pointer with poll()
> semantics that a SAPI or one extension can claim, and (2) a registry of per-request state
> so a SAPI can set a request aside, then an FPM worker mode built on both. None adds PHP
> symbols. I read your RFC and PR: as I understand it your ABI provides the engine
> notification points and leaves IO blocking, so the hook looks complementary, but I may be
> wrong about how a scheduler on your ABI would want to be told about waits. Could we
> compare the two for ten minutes, by mail or call? I would rather change my proposal than
> have two incompatible ones. Thanks.

**To the author of the IO-hooks pull request that is a prerequisite for the above (role:
author of PR 22538)**

> Hi, I saw your pull request about signal handlers around restarted syscalls and the note
> that IO hooks are in progress. I have a hook with poll() semantics (draft attached/linked).
> Is yours in the same space? If so I would like to look at yours before posting so the two
> do not collide, and I am happy to drop mine if yours covers it.

**To the FPM maintainers (role: sapi/fpm maintainer)**

> Hi, I would like to propose an opt-in FPM mode: a pool with worker.script runs a script once
> per child and hands it requests through php_worker_handle_request(), optionally several
> at a time with fibers. Classic pools are unchanged. The change in sapi/fpm is about
> 12,900 lines of which most are tests. Before I write the RFC: is there anything in the
> process manager or scoreboard you would not accept, and is there prior FPM work I should
> read besides the early-bootstrap pull request? I can walk you through it at whatever depth is
> useful.

**To the maintainer of the Polling API (role: Polling API author)**: one paragraph asking
whether the hook should be expressed through `php_poll_*` (open issue 1 of piece 1).

**To the ext-parallel maintainer (role: extension maintainer)**: only if piece 6 is posted;
tell them the rule and ask whether the extension should pass a flag instead of copying
`SG(server_context)`.

## Pre-flight checklist for each posting (copy per piece)

- [ ] Draft re-read as a stranger: every term defined, every claim has a test, a source or a
      PENDING marker.
- [ ] No claim about another project that is not tagged and re-verified today.
- [ ] Non-goals state: no new userland async API.
- [ ] BC, performance, security, unaffected versions, open issues, future scope present.
- [ ] Prior discussion section reflects the current state of the Scheduler ABI PR, PR 22538
      and the Polling API.
- [ ] Branch builds and passes in CI on its own, in order.
- [ ] UPGRADING, UPGRADING.INTERNALS and NEWS in the branch describe exactly this piece.
- [ ] Author line, wiki account, discussion thread plan; a second person has read it.
- [ ] Not within two weeks of the freeze or the year end; "intent to vote" mail drafted.
- [ ] Private contacts sent by the author (not by an agent) and answered or waited on.

## Facts to keep straight

- True Async RFC: canceled; 1.6 vote started 2025-11-19 and stopped 2025-11-23; 1.7 never
  voted [verified: wiki page and externals.io, 2026-12-12].
- Scheduler ABI RFC: draft; PR 22561 open [verified, 2026-12-12].
- PR 22538 (signal handlers before syscall restart): open draft [verified, 2026-12-12].
- Polling API: accepted and in the base [verified].
- Everything about other servers' internals: [unverified], not in the bodies.
