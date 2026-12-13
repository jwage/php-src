# Reviewing these drafts

The files `01-io-wait-hook.md` to `06-parallel-compat.md` are drafts of proposals for php-src.
They are not posted to the internals list and are not RFCs yet. This page says what feedback
is useful, how to read the claims in them, and what is decided and what is open. Comments
can go on the pull request that holds this branch or on the pull requests of the topic
branches; nothing here is final, and nobody is asked for a vote.

## What kind of feedback helps

In this order:

1. **Anything that makes a claim wrong.** A statement that does not match the code, a
   benchmark method that cannot show what is claimed, a test that does not test what its name
   says, a platform that is listed as fine and is not.
2. **Missing sections and unanswered questions** that a reviewer on the internals list would
   ask: backward compatibility, impact on an extension or a SAPI you maintain, Opcache and
   JIT, ZTS, Windows, macOS, behaviour of code that does not opt in.
3. **Scope.** Whether a piece is too large to review as one, belongs together with another,
   or should not be proposed at all. Which pieces should be a pull request and which an RFC.
4. **Names.** Functions, pool directives, namespaces, files (`NAMING.md` has the reasons). The
   first public post is the last cheap moment to rename.
5. **The open questions** below and in each draft's "Open Questions" section.

Less useful at this stage: wording and layout preferences, and general views on whether PHP
should have concurrency features. The drafts propose no userland concurrency API; comments
on one are out of scope.

If you maintain an extension that is listed in a draft, the most helpful thing is to read
the line that names it (`EXTENSION-STATUS.md`) and say whether the state or blocking
behaviour described is right.

## How claims are tagged

Every draft starts with a "Verified against" block: the date, the base commit, the branch tip
that was read, and a numbered list of claims with one of four tags.

| Tag | Meaning |
|---|---|
| verified | confirmed against a public source (page, pull request, thread) or by a recorded run, with the date; public sources change, so re-check before relying on one |
| code | true of the code at the named tip; read, not necessarily run |
| test | covered by a named test that passed in the run named |
| pending | not done, not measured or not known; a pending claim is never to be read as true |

In the body the same tags appear inline: [verified: where], [code], [test: name], PENDING.
A claim about another project, runtime or person that is not tagged verified is not in
the body; those are collected at the end of each draft under "Unverified, do not use". A
statement that was relayed to this work (for example in a reply) and has not been read in a
public archive is tagged pending.

Numbers are for one machine and one build unless the text says otherwise. A benchmark
result is reported with its interval where one exists; a difference whose interval contains
zero is called "not distinguishable from noise".

## What is decided and what is open

Decided (changing these needs a reason that is not taste):

- No new userland concurrency API: no `async`, `await`, coroutine, scope or cancellation. The
  only new PHP function is `php_worker_handle_request()` in FPM, plus `zend_test` helpers.
- The feature is opt-in. Classic FPM pools and every SAPI that installs nothing behave as
  before; "no handler installed" falls back to the call that was there.
- Application state is not isolated between overlapping requests. The engine resets what it
  owns; frameworks that keep "the current request" in a shared service need one kernel per
  request or a concurrency of 1.
- Not for mutually untrusted code in one pool.
- The work is split into the pieces in `../RFC-SPLIT.md`, in that order.

Open (comments wanted; the current state is in `00-submission-plan.md`):

- Whether the hook uses `struct pollfd` or the `php_poll_*` API of the Polling API.
- Whether the hook is a pull request or an RFC; whether the registry is an RFC.
- Whether the scheduler is part of the FPM RFC and the foreign-thread fix part of the threads RFC.
- How this relates to the Scheduler ABI RFC and to IO hooks that others may have written.
- Names.
- The version to target.

Known defects and gaps are listed in the drafts, not hidden: the idle accounting of children
with a concurrency above 1 (`04`), the missing php-src-runnable test for the foreign-thread
rule (`06`), no CI run on any branch, no macOS, BSD or Windows build, and no benchmark of a
CPU-bound page.

## What not to read into the drafts

- Nothing has been sent to any person or list. Contact drafts in `00-submission-plan.md` are
  text for the author to edit.
- Mentioning a project or an RFC is not a statement of agreement with it or from it.
- The drafts use roles, not names, for people who are not authors of a cited public RFC.
