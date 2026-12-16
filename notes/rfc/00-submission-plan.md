# Submission plan

DRAFT, updated 2026-12-14. Nothing here has been posted or sent. All contact text is a draft
for the author to edit and send. Roles are used instead of names.

Tags: **verified** = read at a public source or recorded in a run, date given; **code**;
**test**; **pending**. Inline: [verified: where], [code], [test: name], PENDING. See
`REVIEW-GUIDE.md` for what they mean.

## What changed on 2026-12-14

The IO part (piece 1) was rebuilt on the API of php/php-src pull request 23997 instead of an
IO hook of our own: the core is lifted at a pinned commit, our call sites are written on it,
our additions are a separate layer (`BRANCHES.md`, `UPSTREAM-SYNC.md`). The review pull
requests on the fork are numbered as in `BRANCHES.md` (1 core, 14 additions, 3, 5, 15 to 21
call sites, 2 request state, 7 scheduler, 8 FPM worker, 9 threads, 10 parallel, 12 combined,
13 these notes). `rfc/01-io-hooks.md` was rewritten for this layout; the contact drafts below describe
the earlier hook and have not been rewritten; where a sentence here conflicts with
`BRANCHES.md`, `BRANCHES.md` is current. Which form piece 1 takes (a pull request on top of
23997's work, or after it) is not decided and depends on what the PR author wants.

## Process facts that set the calendar

Source: the feature proposals policy of the PHP project (`php/policies`,
`feature-proposals.rst`), fetched 2026-12-13 [verified]; the voting policy and the 2025
RFCs on discussion and voting, read 2026-12-12 [verified]. Re-read all of them on the day
of posting; they changed in 2025 and may change again.

| Rule | Value | Tag |
|---|---|---|
| Announcement | the RFC is announced on the internals list by an author, with an `[RFC]` subject prefix; the clock starts at the list post, not at the wiki edit | verified |
| Cooldown period | 14 days after a Major change to the text, 7 days after a Minor change, none for editorial changes. Whether the first announcement counts as a Major change is read from the wording, not stated | verified / reading |
| Intent to vote | announced 2 to 7 days before the vote opens | verified |
| Vote length | 14 to 28 days | verified |
| Blackout | a vote must not start or end between 2026-12-17 00:00 UTC and 2027-01-10 00:00 UTC | verified |
| Majority | primary vote 2/3 of Yes and No, Abstain ignored; secondary votes by plurality | verified |
| After the vote opens | no Major or Minor text change | verified |
| Rejected proposals | wait 6 months or need a substantial change | verified |
| Who votes | php.net VCS account holders who contributed code, plus community representatives they choose | verified |
| RFC page and wiki account | needs a wiki account; whether RFC karma is already granted to the author's account is not known | pending |
| When a plain pull request suffices | the feature proposals policy says nothing. The 2025 release-process RFC says a feature may be proposed as a GitHub PR unless a core developer objects, and that user-facing language changes always need an RFC. Whether that RFC is in effect in practice is not verified | pending |
| Feature freeze of the next release | not looked up; the RFC how-to mentioned a mid-August cut-off | pending |

Weekdays: 2026-12-13 is a Sunday; 2027-01-10 is a Sunday.

## Earliest feasible dates, given today is 2026-12-13

Counting only the rules above and assuming the drafts are posted without any later Major
change (one Major change restarts a 14-day cooldown, a Minor change a 7-day one):

| Step | Theoretical earliest | Recommended earliest | Why |
|---|---|---|---|
| Private contact (drafts below, sent by the author) | 2026-12-14 | 2026-12-14 to 2026-12-20 | needs no calendar; answers are the input to everything else |
| Discussion start (post on internals) | 2026-12-14 | 2027-01-12 (Tuesday) | the checklist is not done (CI never ran, unused-path ZTS, renames, Windows build, the defect in `04`); a post just before the holidays gets less reading |
| End of cooldown | 2026-12-28 | 2027-01-26 | 14 days after the start |
| Intent to vote mail | 2027-01-03 to 2027-01-08 (for a vote on 2027-01-10) | from 2027-01-26 | 2 to 7 days before the vote; not before the cooldown ends |
| Vote opens | 2027-01-10 00:00 UTC (the first instant after the blackout, as the wording reads) | 2027-01-28 at the earliest | cannot start in the blackout; a vote that started before 2026-12-17 would have had to end before it, impossible with 14 days |
| Vote closes | 2027-01-24 to 2027-02-07 | 2027-02-11 at the earliest | 14 to 28 days |

These are lower bounds. Comparable proposals took much longer: the Polling API thread ran
from 2025-10-30 to a vote opening 2026-05-20, about 6.5 months; the URL parsing API about a
year [verified: RFC pages and threads, read 2026-12-12]. Plan for months per piece and for
text changes during the discussion; each Major one costs 14 days. A vote that does not
reach a clear 2/3 is not repeated for 6 months without substantial change, so count the
likely votes before calling one (a 54 % result failed in the past).

Suggested order in time (all dates are targets, not promises):

1. 2026-12-14 to 2026-12-20: private contacts; fix the defect and finish the checklist for
   piece 1 on the branches.
2. 2027-01-12 or later: piece 1 post (PR plus internals note; RFC text ready, see below).
3. About 4 to 6 weeks later: piece 2 as an RFC, once the questions on piece 1 are settled.
4. After pieces 1 and 2 have been discussed for at least a month, and preferably after piece
   1 is decided: piece 4 (with the scheduler as a section) as an RFC.
5. After piece 4's vote: piece 5.
6. Small independent fixes (below) whenever they are ready.

## Pieces: form, order, dependencies

| # | Piece | Branch | Depends on | Form | Draft |
|---|---|---|---|---|---|
| 1 | IO operations on the API of 23997: lifted core, additions (can-yield, helper pool), call sites | io-hook, io-additions, io-streams, io-files, io-sockets, io-dns, io-process, io-time-select, io-ftp, io-curl, io-pgsql (PRs 1, 14, 3, 15 to 21, 5) | none; builds on 23997's API | undecided: depends on the state and wishes of the PR author. A PR plus internals post is the likely form; RFC text for the earlier design exists (`01` Part D, out of date) | `01-io-hooks.md` (earlier design) |
| 2 | Request state registry, worker lifecycle | request-state | none in code, but its branch is based on `topic/io-all` (a CI base) | RFC (C API only, so a PR is allowed by the unverified 2025 policy, but 27 extensions change and it needs a sponsor) | `02-request-state-registry.md` |
| 3 | SAPI-neutral scheduler | worker-scheduler | 1, 2 | not alone; a section of 4 | `03-worker-scheduler.md` |
| 4 | FPM worker mode and async worker mode | fpm-worker | 1, 2, 3 | RFC (new PHP function in FPM, new pool directives: user-facing) | `04-fpm-worker-mode.md` |
| 5 | `worker.threads` | fpm-threads | 4 | RFC with its own primary vote (or a secondary vote in 4) | `05-fpm-threads.md` |
| 6 | Foreign-thread fix and tests | parallel-compat | 5 | plain PR as a commit of 5, with a test that needs no ext-parallel | `06-parallel-compat.md` |

Which piece is eligible for a plain pull request under the 2025 release-process policy
(unverified in practice): 1 (C API only, no PHP symbol); 6 (a bug fix); the two Zend
commits `fe7ddc82ae` (TSAN fiber annotations) and `5228502b7c` (race-free fiber page size),
which stand alone and help upstream under ThreadSanitizer. Pieces that need an RFC: 4 and 5
(user-facing function and directives); 2 is C API only but large and is better as an RFC;
3 is not submitted alone. Whichever the policy says, ask on internals first which form
the maintainers want; a core developer may ask for an RFC for piece 1 as well.

Pieces 1 and 2 can go in either order or in parallel; post 1 first because it is the least
visible and is the base of the rest. Each later piece quotes the earlier ones as merged or
as under discussion, never as given. Present the whole plan once, before piece 1, so
reviewers see where it goes.

## Decisions still open (author)

1. Real name, email and wiki account for the RFC author line; whether RFC karma exists for
   that account (the user can already vote).
2. Piece 1: PR first or RFC first (see the table above).
3. (Closed 2026-12-14.) The signature question of the earlier hook no longer applies: the API is
   23997's. What remains is how our additions are offered; see `REVIEW-DEFERRED.md`.
4. Scheduler (3): decided 2026-12-13 to keep it a separate, small piece. The question "who
   uses it?" is answered in its description (the FPM piece, 4) or by a `zend_test` consumer.
   Whether it shares RFC text with 4 is decided later, only if reviewers ask for a consumer.
5. Foreign-thread fix (6): decided 2026-12-13 to keep it separate (a fix plus a test, a
   plain-PR candidate). Smaller pieces review and merge more easily.
6. History: the topic branches are merge-heavy (syncs, review bases; `topic/request-state`
   carries about 80 commits, not squashed). A PR to php-src wants
   a clean series. Decide whether to rebuild linear branches on a new base and, only on the
   fork, force-push; no rewrite of any pushed branch without a separate decision. New
   branches are needed for php/php-src in any case.
7. Contact with the Polling API author, the Fibers authors and the Scheduler ABI RFC
   author: drafts below; the author sends them.
8. Whether to name the in-progress upstream work (Scheduler ABI, PR 22538, PR 23997) in the
   posts. Piece 1 builds on 23997 and must say so.
9. What goes on the branches before posting: the idle accounting fix and the `worker-gap-*`
   tests (`04`); the three local portability commits; the reconciliation of the page-size
   atomic (GCC builtins pushed, C11 atomics local).
10. Target version (8.7 as read from master today, or later) and the answer to the
    global-state-under-suspension objection (opt-in per pool).
11. Whether the notes branch and PR #13 stay public.

## Before each piece

### All pieces
- Rebase or merge on current upstream master; re-run the full relevant suites; keep logs.
- Re-verify every **verified** claim against its source on the day of posting; update dates.
- Read the live policy again: cooldown, intent to vote, blackout.
- Check the target version and the release schedule for feature freeze.
- `git diff --check`, no references to files that are not in the tree, no personal names.
- Remove a **PENDING** marker only by filling in a measured number with its log.
- Get CI results for the tips to be posted (pull request 12 is the vehicle on the fork). Without
  them the Windows, macOS, 32-bit, ASAN and ZTS jobs of php-src are unknown.

### Piece 1
- Unused path: measured on the earlier layout (NTS release, within noise except one fixed
  path; the combined-branch description reports about 2 % for every test). Not re-measured
  on the rebuilt stack: re-measure NTS and ZTS on the tip that will be posted.
- Re-read 23997 at its current head, diff against the pin (`UPSTREAM-SYNC.md`), port.
- Every call-site branch has a test that the no-provider behaviour is unchanged; check
  that on the posted tips.
- CI of the series alone (branches in order); the combined branch (PR 12) exists for CI.
- Build on macOS and a BSD if available; Windows build of the stubs and of the atomics.
- Private contact (drafts below).

### Piece 2
- Per-switch cost measurement; unused-path number for the branch alone.
- List which entries need `ZEND_TLS` boot state under ZTS (only `spl` checked).
- Module API number: the branch does not touch it; confirm what policy expects.
- Maintainer heads-up for the ~27 extensions, sent as one message listing the entries.

### Piece 3 / 4
- Re-run the headline benchmark table with the committed scripts; add hello-world and
  CPU-bound rows.
- Put the idle accounting fix and its test on the branch.
- Decide whether the `worker-gap-*` tests (failure cases, FastCGI input) go on the branch.
- Explain the opcache-restart test flake (3 to 7 % under load, not reproduced in three runs).
- Search public code for an existing `php_worker_handle_request` symbol.
- Re-read the early-bootstrap FPM pull request and write the answer to its concerns.
- Test matrix with commonly used extensions (xdebug, newrelic, pcov), or state "untested".
- FPM maintainer heads-up before the RFC.

### Piece 5
- CPU-bound benchmark of threads against processes; TSAN re-run on c4758cff73 and on the
  branch alone.
- Decide the vote form (separate RFC or secondary vote).

### Piece 6
- A test that does not need ext-parallel.

## Contacts (drafts, UNSENT)

**UNSENT. None of these has been sent, to anyone.** They are text for the author to edit and send
(or not). Contact is private and only about the shape of the work, not to ask for votes.
Recipients are given by role, never by name. A private reply is never quoted as an endorsement;
summarise any substantive answer on the list or in the Changelog so the record is public.
Rewritten 2026-12-14 for the layout of `BRANCHES.md` (IO layer on the API of php-src PR 23997).

**To the author of the Scheduler ABI RFC (role: engine-level scheduler proposer).** The opening is
the overlap in purpose and the wish to avoid surprising them.

> Hi, I have been working on a set of changes in the same area as your scheduler RFC and would
> like to avoid surprising you. I plan to propose (1) call sites and a few additions on top of
> the IO operations API of php-src PR 23997, so that a SAPI can park a wait, and (2) a
> registry of per-request state so a SAPI can set a request aside, then an FPM worker mode
> built on both. None adds PHP symbols other than one function in FPM. I read your RFC and
> PR: as I understand it your ABI provides the engine notification points and leaves IO
> blocking, so the two look complementary, but I may be wrong about how a scheduler on your
> ABI would want to be told about waits (a thread has one IO provider). Could we compare the
> two for ten minutes, by mail or call? I would rather change my proposal than have two
> incompatible ones.

**To the PR author of 23997 (role: author of the IO hooks work).** Whether and how to contact is a
separate decision.

> Hi, I read php-src PR 23997 and have written call sites and a few additions on top of its
> API (a provider that registers from a module, a can-yield query, a helper-thread pool,
> sites it does not convert such as pgsql, ftp, session files and mail). The branches are
> in a fork, for review only. Is the API stable enough to build on, and would you prefer the
> call sites to wait until your series is split? I would rather follow your plan than
> diverge from it.

**To the FPM maintainers (role: sapi/fpm maintainer; may be the same person as the Polling API
author).**

> Hi, I would like to propose an opt-in FPM mode: a pool with worker.script runs a script once
> per child and hands it requests through php_worker_handle_request(), optionally several
> at a time with fibers. Classic pools are unchanged. The change in sapi/fpm is large, and most
> of it is tests. Before I write the RFC: is there anything in the process manager or
> scoreboard you would not accept, and is there prior FPM work I should read? I can walk you
> through it at whatever depth is useful.

**To the author of the "Request lifecycle hooks" RFC (role: author of a related public RFC).**
`RELATION-TO-REQUEST-LIFECYCLE-HOOKS.md` maps the two.

> Hi, I read your request lifecycle hooks RFC and compared it with a request state registry I am
> working on, which also resets state between requests of a worker but adds suspend and resume
> for several requests in one thread. The two overlap in the session, filter and standard
> extensions. Would you be open to a short exchange on whether the two should share a call site
> (your `php_request_end()` calling our reset) or stay separate?

**To the maintainer of the Polling API (role: Polling API author):** one paragraph asking whether
a wait through the provider should also apply to `Io\Poll\Context::wait()` (open question 4 of
piece 1).

**To the ext-parallel maintainer (role: extension maintainer):** only if piece 6 is posted; tell
them the rule and ask whether the extension should pass a flag instead of copying
`SG(server_context)`.

## Pre-flight checklist for each posting (copy per piece)

- [ ] Draft re-read as a stranger: every term defined, every claim has a test, a source or a
      PENDING marker; the "Verified against" block is current for the tip being posted.
- [ ] No claim about another project that is not tagged and re-verified today.
- [ ] Non-goals state: no new userland async API.
- [ ] BC, performance (including cost when unused), security, impact on extensions, SAPIs,
      Opcache and JIT, ZTS and platforms, Open Questions, Rejected Features, Future Scope,
      Changelog, voting wording present.
- [ ] Relationship to `Io\Poll` and the Scheduler ABI RFC reflects the current state of the
      RFC, PR 22561, PR 22538 and the Polling API (re-read them).
- [ ] Branch builds and passes in CI on its own, in order. (Results not recorded here.)
- [ ] UPGRADING, UPGRADING.INTERNALS and NEWS in the branch describe exactly this piece.
- [ ] Author line, wiki account, RFC karma, discussion thread plan; a second person has read it.
- [ ] Subject line starts with `[RFC]`; announced by an author on internals; the clock starts
      at that post.
- [ ] Cooldown: 14 days after a Major change, 7 after a Minor one; a text change restarts it.
- [ ] Intent to vote mail drafted; sent 2 to 7 days before the vote.
- [ ] Vote dates: 14 to 28 days; does not start or end between 2026-12-17 and 2027-01-10;
      not near the feature freeze.
- [ ] Likely votes counted; the secondary votes (names) fixed before the vote opens.
- [ ] Open Questions section empty; no text change after the vote opens.
- [ ] Discussion and vote archive links added to the RFC.
- [ ] Private contacts sent by the author (not by an agent) and answered or waited on.
- [ ] No company or private analysis in the text.

## Facts to keep straight

- True Async RFC: canceled; 1.6 vote started 2025-11-19 and stopped 2025-11-23; 1.7 never
  voted [verified: wiki page and externals.io, 2026-12-12].
- Scheduler ABI RFC: draft v0.9; PR 22561 open, created 2026-07-02 [verified, 2026-12-12].
- PR 22538 (signal handlers before syscall restart): open draft [verified, 2026-12-12].
- Polling API: accepted and in the base [verified].
- PR 23997 (IO hooks PoC): draft, head `4c3a94e12d4c15cd58dc298048e04abd841c8f90` when last
  read 2026-12-13; our series builds on its API (`UPSTREAM-SYNC.md`).
- Pull request 12 on the fork exists to run CI on the combined tree; its results are not
  recorded in these notes. The public fork branches are the only copy of the work that is visible.
- Everything about other servers' internals: [unverified], not in the bodies.
