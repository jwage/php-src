# Keeping in step with the IO hooks work in php-src (pull request 23997)

Our IO series continues the API of php/php-src pull request 23997. It does not replace
it: the core is lifted from the pull request at a pinned commit with names and signatures
unchanged, our call sites are written on that API, and what the pull request does not have
is added in a separate layer. This file says what we last read, what was taken and what was
not, and how an update is ported (the hybrid lift approach).

## Pin

| What | Value |
|---|---|
| Pull request 23997 head last read | `4c3a94e12d4c15cd58dc298048e04abd841c8f90` (draft) |
| Merge base with master | `749de79652bd94839fd024da7633a8b5cf4fafb0` |
| Pull request 22538 head last read | `14f5b7fe6dc51a70a6d55459400137572717abaa` (draft; not an ancestor of 23997) |
| Date read | 2026-12-13 |
| Where the lift lives | `topic/io-hook` (pull request 1 on the fork); the curl engine is lifted separately on `topic/io-curl` |
| Mapping of our sites to theirs | `PR23997-COMPARISON.md` |

The pin has not been re-read since 2026-12-13. Nothing in these notes says the pull
request is unchanged after that date.

## What was taken, what was changed, what was not taken

| Part | State |
|---|---|
| Core: typed ops, `php_io_run()`, provider embedded in `php_io_hooks`, absolute `php_deadline`, wrappers, stream freeze, registrations | Lifted, names and signatures unchanged (`topic/io-hook`) |
| Stream flags | Renumbered (`PHP_STREAM_FLAG_IN_USE 0x2000`, `NO_IO_REGISTRATION 0x4000`, `READ_LOST 0x8000`, `NO_IO_HOOKS 0x10000`): the pin's values collide with flags of this tree |
| `ext/standard/io_poll.h` weak handle | A minimal implementation (internal class, no userland methods) |
| Call sites of the pull request | Not lifted, except the curl engine. Our call sites are written on the API by us |
| Making descriptors non-blocking when no provider is installed | Not taken (see decisions below) |
| Userland `Io\Hooks` API, `Io\Poll` weak-handle methods, the Ring, `php_network.h` `*_stream` variants, Windows pipes | Not lifted |
| A fix on top of the lift | `php_io_waitpid()` on an already collected child ends at once (`waitpid_gone.phpt`) |
| Additions (ours, own files, no struct or function of the pull request touched) | `php_io_hooks_ext_register()`, `php_io_can_yield()`, `php_io_hooks_owner()`, `php_io_failed_by_exception()`, the helper-thread pool, the persistent-connection rule (`topic/io-additions`) |

Files lifted verbatim are named in the commit that adds them; the commit message carries
the pinned commit. Nothing is taken without saying so.

## Procedure when the pull request changes

1. Fetch the new head. Diff `pin..head`, limited to the files we lifted or mirrored, to the
   header contract text, and to the call sites they convert in areas we also convert.
2. Classify each change: API change, behaviour change, new site, new test, irrelevant.
3. Port in this order: the lifted core on `topic/io-hook` (a labelled commit; keep the lift
   commit itself untouched so the diff against the pin stays readable); then the additions
   layer, which changes only if an API change forces it; then the call-site branches that
   depend on the changed part, lowest first; then the scheduler, which is a provider.
4. Rebuild, rerun the suites of each touched branch (see `BRANCHES.md`), update the pin and
   the date above.
5. Write down what moved that affects an open question or a claim in these notes (for
   example, if their provider starts to survive request shutdown, the persistent-provider
   question in `REVIEW-DEFERRED.md` closes).
6. Where they now convert a site we also convert, compare the two and keep one; say which
   in the commit message.

## Rules

- No contact with the PR author comes out of this procedure. Any message
  to them is a separate decision.
- Claims about what the pull request covers are checked against the pinned head, not
  recalled. An earlier claim that its `exec()` family stays blocking was wrong and has been
  corrected.
- Statements here describe our branches and the pinned head. They are not a judgement of
  the pull request.

## Decisions about differing from, or following, the pull request (2026-12-13)

| Question | Decision | Why |
|---|---|---|
| The pull request makes sockets non-blocking in its default path even with no provider installed (a compatibility note in its RFC) | **We differ.** With no provider, nothing changes at any converted site | Compatibility for code that never opts in is the property our series promises. Kept as an open question for the PR author. |
| How an aborted request unwinds out of a wait | **We follow.** A wait that is cut short returns failure with `ECANCELED` and an exception pending, not `zend_bailout()`. The scheduler throws `zend_throw_unwind_exit()` | Their frame bookkeeping (stream in use, operations in flight) is undone only on the exception path; a bailout skips it. The exception is not catchable by the request's own `catch` blocks. |
| Provider lifetime | **Per request, as in the pull request.** `php_io_hooks_request_shutdown()` clears the provider at RSHUTDOWN. A reserved flag (`PHP_IO_HOOKS_EXT_F_PERSISTENT`) is refused today | The worker is one engine request, so installing at the worker entry works; under ZTS each worker thread installs its own. See decision D2 in `REVIEW-DEFERRED.md`. |
| Provider ownership | The pull request's rule: a second `php_io_hooks_register()` is refused. Our `php_io_hooks_owner()` only names the holder for messages | Replaces the earlier claim/release functions. |
| `Io\Poll\Context::wait()` | **Documented as following; the code on `topic/fpm-worker` differs.** The text said it is not routed through the provider. Commit af7184f3f0 (test `ext/standard/tests/poll/poll_wait_scheduler.phpt`) makes the poll backends wait through the provider when the thread can yield. Which of the two is intended is not settled in these notes. | See D5 and `rfc/01-io-hooks.md`, open question 4. |
| curl | **We lift their engine** (`curl_multi_socket_action` plus one Any operation) and keep `curl_exec()` unchanged while no provider is installed | Their engine is the more complete one; our earlier curl code was dropped. |
