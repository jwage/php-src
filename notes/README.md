# Notes for the FPM worker mode work

This branch holds the working notes of the FPM worker mode / IO wait hook work
that are deliberately kept out of the pull requests: decision logs, branch
workflow, benchmark write-ups, comparisons with other runtimes and the
experiment code. The pull requests carry the code, the tests and the
documentation that belongs in php-src (`NEWS`, `UPGRADING`,
`UPGRADING.INTERNALS`, `.conf.in` comments, header comments).

| File | What it is |
|---|---|
| `BRANCHES.md`, `branch-sync.sh` | How the topic branches fit together and how to keep them in sync |
| `RFC-SPLIT.md` | How the work splits into proposals, sizes and limits |
| `NAMING.md` | Naming decisions and their reasons |
| `EXTENSION-STATUS.md` | Review log of every bundled extension for per-request state |
| `BENCHMARKS.md` | Benchmarks, method and caveats |
| `RELATION-TO-OTHER-WORK.md` | Relation to Io\Poll, the Scheduler ABI work, True Async, ext-parallel, Fibers and other runtimes |
| `ECOSYSTEM-COMPATIBILITY.md` | Experiments with Revolt, Amp, ReactPHP and Symfony |
| `LANGUAGE-PRECEDENTS.md` | How other languages make blocking code cooperative (claims marked verified, unverified or inferred) |
| `reactphp-experiment/` | Experiment code |

Claims marked unverified in these files have not been checked against a
primary source.
