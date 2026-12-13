# Known limitations and deferred review items

An internal code review of the whole series (2026-12-13) found about 100 items. Almost all
were fixed. This file lists what was **deliberately not changed yet**, and why, so that
reviewers know we are aware of each one. Each is a candidate for a question during review.

Status words: *Open question* = needs a decision from reviewers; *Limitation* = known,
accepted for now; *Later* = will be done, not in this round.

## Hook (`topic/io-hook`)

| Item | Kind | Why not changed |
|---|---|---|
| The hook has five public entry points (handler, owner name, can-yield query, claim, release) | Open question | A single struct-based registration would shrink the surface, but every later branch uses the current functions. Changing it before reviewers say they prefer it costs a lot for a guess. Also listed in `rfc/01-io-wait-hook.md`, open question 9. |
| The helper threads of `php_offload_run()` are detached, never stopped or joined | Open question | They are idle in a condition wait and harmless at process exit. Stopping them needs a process-wide lifecycle design because the pool is shared by all PHP threads. `rfc/01-io-wait-hook.md`, open question 10. |
| `php_select_yielding()` and `php_waitpid_orphan()` are new public functions | Open question | They replace three copies of the same select logic and fix zombie children after an aborted request. They add to the API surface in the first row. |

## Streams and sockets

| Item | Kind | Why not changed |
|---|---|---|
| ST-5: a `fcntl(F_GETFL)` per call on the pipe read path, only with a handler installed | Limitation | Caching the flag in the stream data would go stale if another holder of the same file description toggles `O_NONBLOCK`. The cost is small and only present with a handler. |
| Linux-only paths not run on the author's machine: AF_UNIX connect with a full backlog, the datagram send backoff, `gethostbyname_r`'s `h_errno`, the glibc resolver | Limitation | Written and reviewed, covered by tests where a test could be written on macOS. They need a Linux run before the series is proposed. |

## PostgreSQL

| Item | Kind | Why not changed |
|---|---|---|
| Multi-host failover when the first host never answers | Limitation | libpq has no public call to move to the next host from outside. With a handler installed, the attempt fails at the end of the whole `connect_timeout` budget without trying the next host. Options: split the host list ourselves from `PQconninfoParse`, or ask libpq for a public next-host call. Hosts that refuse or fail are still skipped. |
| No default connect timeout under the hook (the old 60 s default is gone) | Limitation | Matches libpq without a hook. A stuck wait ends through the request's own timeout or abort. |
| A different fiber of the same request waits up to 30 s on a command its sibling left unread | Limitation | Fibers of one request share one connection. Waiting is the safe answer; a command from the same fiber discards unread results as `PQexec()` does. |

## Request state (`topic/request-state`)

| Item | Kind | Why not changed |
|---|---|---|
| RS-21: boot state kept in thread-local statics of about ten extensions instead of module globals | Later | After the lifetime fix there is no functional effect. Moving them touches ten extensions for no behavior change, which makes the series harder to review. |
| RS-25: the registry API is large and some FPM bookkeeping lives in `main/` | Later | To be moved into the SAPI when the branches are split for submission, so that less is asked of core. |
| `mysqli` persistent connections with interleaved requests | Limitation | Needs a live server to test; persistent connections are documented as ignored under the hook for pdo_sqlite. |

## Not run

Windows (MSVC), the BSDs, musl and Linux x86_64 were not built. Eventport was not run.
macOS and Linux arm64 were built and tested; the FPM tests run on Linux arm64 only.
