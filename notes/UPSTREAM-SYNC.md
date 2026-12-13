# Keeping in step with the IO hooks work in php-src

Our series is meant to continue the IO hooks work in php/php-src pull request 23997, not to
replace it: the shared operations use that API (same names and signatures), and the sites it
does not convert, plus the pieces a worker needs and it does not have, are added on top.
This file says what we last read and how an update is ported.

## Pin

| What | Value |
|---|---|
| Pull request 23997 head last read | `4c3a94e12d4c15cd58dc298048e04abd841c8f90` (draft) |
| Merge base with master | `749de79652bd94839fd024da7633a8b5cf4fafb0` |
| Pull request 22538 head last read | `14f5b7fe6dc51a70a6d55459400137572717abaa` (draft; not an ancestor of 23997) |
| Date read | 2026-12-13 |
| Mapping of our sites to theirs | `PR23997-COMPARISON.md`; the detailed mapping is kept with the working notes |

Files taken verbatim from the pull request are named in the commit that adds them and carry
the pinned commit in the commit message. Nothing is taken without saying so.

## Procedure when the pull request changes

1. Fetch the new head. Diff `pin..head`, limited to the files we lifted or mirrored and to the
   call sites they converted.
2. Classify each change: API change, behaviour change, new site, new test, irrelevant.
3. Port: update the mirrored layer first, then the call sites that depend on it. Our additions
   layer (offload, can-yield, claim, provider that survives shutdown) changes only if an API
   change forces it.
4. Rebuild, rerun the suites, update the pin and the date above.
5. Write down what moved that affects an open question or a claim in these notes (for example
   if their provider starts to survive request shutdown, that open question closes).

## Rules

- No contact with the authors comes out of this procedure. Any message to them is a separate
  decision.
- Claims about what the pull request covers are checked against the pinned head, not recalled.
  An earlier claim that its `exec()` family stays blocking was wrong and has been corrected.

## Decisions about differing from, or following, their design (2026-12-13)

| Question | Decision | Why |
|---|---|---|
| Their default path makes sockets non-blocking even with no provider installed (a compatibility note in their RFC) | **We differ.** With no provider, nothing changes, consistently across every converted site, even though their version does change it | Compatibility for code that never opts in is the property our series promises; we do not want to inherit a behaviour change for everyone. Kept as an open question for the authors. |
| How an aborted request unwinds out of a wait | **We follow them.** A wait that is cut short returns FAILURE with an exception pending, not `zend_bailout()` | Their frame bookkeeping (stream in use, operations in flight) is only undone on the exception path; a bailout skips it. Open point to verify: the abort must not be catchable by the request's own `catch` blocks (an unwind-exit style exception, as `exit()` uses). |
