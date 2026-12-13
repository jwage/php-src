# Benchmarks

One Symfony 7 page (Twig, 20 list items) that first waits 20 ms on Postgres
(`pg_sleep`), the shape of a request that spends most of its time on IO.
14 cores in one container, Postgres in a second container, `wrk -t4 -c128`,
12 s after a 4 s warm-up, PHP 8.7-dev (master), opcache on, Symfony `prod`.
FPM sits behind nginx (4 workers); FrankenPHP and ReactPHP are hit directly.
`rps` is requests per second, `p50`/`p99` are latency, `MB` is the total
resident memory of every PHP process.

| server | processes x concurrency | rps | p50 | p99 | MB |
|---|---|---:|---:|---:|---:|
| classic mode | 14 | 529 | 235 ms | 335 ms | 536 |
| classic mode | 48 | 1,119 | 110 ms | 192 ms | 1,364 |
| FPM worker | 14 | 669 | 189 ms | 207 ms | 651 |
| FPM worker | 48 | 2,291 | 56 ms | 65 ms | 1,742 |
| FrankenPHP worker | 14 threads | 677 | 187 ms | 206 ms | 316 |
| FrankenPHP worker | 48 threads | 2,323 | 57 ms | 62 ms | 357 |
| FPM async worker | 2 x 32 | 2,711 | 44 ms | 121 ms | 266 |
| FPM async worker | 2 x 64 | 4,641 | 26 ms | 53 ms | 270 |
| FPM async worker | 4 x 32 | 5,385 | 23 ms | 38 ms | 335 |
| FPM async worker | 7 x 16 | 5,191 | 24 ms | 34 ms | 431 |
| FPM async worker | 14 x 16 | 5,873 | 21 ms | 28 ms | 664 |
| ReactPHP, blocking code, IO hook | 2 | 4,988 | 23 ms | 77 ms | 279 |
| ReactPHP, blocking code, IO hook | 7 | 5,827 | 21 ms | 37 ms | 490 |
| ReactPHP, blocking code, IO hook | 14 | 5,958 | 21 ms | 30 ms | 784 |
| ReactPHP + async pg (rewritten) | 2 | 5,233 | 22 ms | 75 ms | 278 |
| ReactPHP + async pg (rewritten) | 7 | 5,844 | 21 ms | 39 ms | 484 |
| ReactPHP + async pg (rewritten) | 14 | 5,832 | 21 ms | 35 ms | 776 |

Classic opens a database connection per request in this table (see the sweep
below for persistent connections).

## How to read it

- A process that waits on IO serves one request at a time (classic, FPM
  worker, FrankenPHP worker): throughput is processes / 22 ms, so it grows only
  with more processes and more memory. FPM worker and FrankenPHP worker match
  within noise.
- Letting one process serve several requests while it waits (FPM async,
  ReactPHP) reaches the same ceiling with 2 to 7 processes. Around 5,500 to
  6,000 rps every row is limited by the machine (wrk, nginx and 14 processes
  share the 14 cores), so the top rows are tied.
- Async worker mode is also bounded by its concurrency: 2 x 32 is 64 requests in flight, and
  64 / 22 ms is about 2,900 rps however much CPU is spare. With 128 client
  connections it needs 2 x 64 or more (4,641) to keep up. ReactPHP has no such
  limit, which is why it leads at 2 processes (4,988 to 5,233 against 4,641);
  the rest of that gap is the nginx and FastCGI hop.

## Sweep: how the gain depends on the wait

Same page, same machine, with the database wait changed (`pg_sleep`). Classic
FPM uses persistent database connections here (the table above opens one per
request, which is why its 20 ms row is lower than this one). Requests per second.

| wait | classic 14 | classic 48 | FPM worker 14 | FPM async 14 x 16 | async / worker | async / classic 48 |
|---:|---:|---:|---:|---:|---:|---:|
| 0 ms | 5,705 | 7,489 | 17,244 | 27,875 | 1.6x | 3.7x |
| 1 ms | 3,453 | 6,026 | 5,285 | 18,766 | 3.6x | 3.1x |
| 5 ms | 1,980 | 5,276 | 2,476 | 14,339 | 5.8x | 2.7x |
| 20 ms | 632 | 2,176 | 672 | 5,888 | 8.8x | 2.7x |
| 100 ms | 135 | 463 | 137 | 1,245 | 9.1x | 2.7x |

Memory in the sweep: classic 14 about 537 MB, classic 48 about 1,365 MB, FPM
worker 14 about 651 MB, FPM async 14 x 16 about 665 MB.

- Worker and async use the same 14 processes, so "async / worker" isolates what
  overlapping the waits gives: little at no wait, about 9x once the wait
  is much longer than the CPU time of a request. The ceiling is about
  (cpu + wait) / cpu; at 100 ms it is cut short by the 128 connections of the
  load generator.
- Part of the gap to classic at 0 ms is worker mode (no per-request framework
  boot), not async.
- Against 48 classic children (more than 3x the processes and about twice the
  memory) async keeps a 2.7x to 3.7x lead.

## The ReactPHP rows with the IO hook

These run the unmodified blocking Symfony controller inside the ReactPHP loop:
the core IO hook points at the loop and each request is a fiber. See
[reactphp-experiment](reactphp-experiment/README.md).

## What the ReactPHP (async pg) row required

The same Symfony kernel runs inside a ReactPHP HTTP server, but the controller
had to be rewritten to wait on a non-blocking Postgres client (a small adapter
over ext/pgsql driven by the ReactPHP loop) and the request runs in a fiber.
The FPM async rows run the unmodified blocking controller (PDO) and change
only the pool configuration. The kernel's shared services are not isolated between overlapping requests, in
the ReactPHP server and in async worker mode alike (see ISOLATION.md, "Frameworks"):
this page reads nothing from the request after it waits, so it is not affected,
but a real Symfony application is not safe in async mode as it is.

## FrankenPHP rows

FrankenPHP has an async worker mode built on the same IO wait hook (a
`concurrency` option, one fiber per request, one booted kernel per request in
flight). These rows were measured with the same page and `wrk -t4 -c128` (12 s
after a 4 s warm-up), each row twice in alternating order (A then B). They were
taken by a separate run of the harness, so compare them with the table above
only loosely. The FrankenPHP async rows ran on a ZTS build of this branch; the
FPM rows on the NTS build. Every figure is a single run per pass; differences of
a few percent are noise.

ms=20 (requests per second, A / B)

| server | procs x concurrency | A | B | p99 (B) | MB (B) |
|---|---|---:|---:|---:|---:|
| FPM worker | 14 | 671 | 672 | 207 ms | 485 |
| FPM worker | 48 | 2,294 | 2,311 | 62 ms | 1,633 |
| FPM async | 4 x 32 | 5,405 | 5,350 | 41 ms | 156 |
| FPM async | 14 x 16 | 5,729 | 5,943 | 27 ms | 500 |
| FrankenPHP classic (no worker) | 14 threads | 546 | 443 | 515 ms | 116 |
| FrankenPHP classic (no worker) | 48 threads | 1,144 | 1,162 | 181 ms | 158 |
| FrankenPHP worker | 14 threads | 644 | 675 | 204 ms | 130 |
| FrankenPHP worker | 48 threads | 2,316 | 2,325 | 62 ms | 175 |
| FrankenPHP async | 2 x 64 | 5,147 | 5,051 | 67 ms | 141 |
| FrankenPHP async | 4 x 32 | 5,501 | 5,536 | 46 ms | 152 |
| FrankenPHP async | 14 x 16 | 4,321 (low) | 5,975 | 27 ms | 248 |
| ReactPHP, IO hook | 14 | 5,897 | 5,868 | 34 ms | 685 |

ms=1

| server | procs x concurrency | A | B |
|---|---|---:|---:|
| FPM worker | 14 | 5,117 | 5,206 |
| FPM async | 14 x 16 | 16,855 | 18,942 |
| FrankenPHP worker | 14 threads | 5,602 | 5,699 |
| FrankenPHP async | 4 x 32 | 15,411 | 15,901 |
| FrankenPHP async | 14 x 16 | 14,690 | 14,850 |
| ReactPHP, IO hook | 14 | 19,742 | 20,411 |

At 20 ms the async rows are tied at the limit of the machine, whichever server
runs them; FrankenPHP's plain worker behaves like FPM worker mode (about 650 rps
with 14 threads, 2,300 with 48). At 1 ms FrankenPHP async is about 2.7 times its
plain worker but behind FPM async and ReactPHP, probably the cost of the
request and response path through Go; this was not profiled. Two first-pass
rows (FrankenPHP async 14 x 16 and FPM async 2 x 64) were low and are start-up
artefacts or unexplained; classic mode with 14 children was broken in pass A.
Later passes: classic mode with 14 children gave 542 and 537 rps; FrankenPHP
async 14 x 16 settled at about 5,900 (the 4,321 was an outlier); FPM async
2 x 64 is bimodal by run order (about 2.7k to 3.2k when run first in a pass,
4.8k to 5.0k in the reverse pass), which looks like a harness effect whose
cause was not found. A CPU profile at 1 ms shows about the same CPU per request
for FrankenPHP async (0.31 ms), FPM async with nginx (0.32 ms) and ReactPHP
(0.32 ms), so the 15 to 25 percent gap at 1 ms is not explained by Go or cgo
time.
Limits of the FrankenPHP port: headers and status are written on the PHP
thread, CPU work does not yield, a real fatal error restarts the worker script
(running requests finish, queued ones are re-served), and static properties and
`$_ENV` are shared between requests.

## Threads against fibers

The rows above compare async with plain workers at 14 and 48 threads while the
load has 128 connections, so the thread count was the limit. With enough
threads plain worker mode reaches the same throughput (FrankenPHP, 20 ms wait,
single run, host not fully quiet):

| setup | req/s | p50 | p99 | RAM |
|---|---:|---:|---:|---:|
| worker mode, 48 threads | 2,309 | 55 ms | 63 ms | not comparable (stray processes) |
| worker mode, 128 threads | 5,633 | 21 ms | 39 ms | 270 MB |
| worker mode, 192 threads | 5,548 | 21 ms | 40 ms | 319 MB |
| async, 4 threads x 32 | 5,392 | 22 ms | 50 ms | 144 MB |

So async does not add throughput over a thread per request in flight; what it
saves is threads and memory (about half the RAM here, on one application), and
it keeps working where the number of waiting requests is too large for one
thread each. NTS builds, which is most distributed PHP and every FPM install,
cannot use threads at all.

## About the memory column

The MB figures above are the sum of the resident size (RSS) of every PHP process.
RSS counts a shared page in each process that has it mapped (the opcache
segment, shared libraries, pages inherited from the FPM master), so with many
FPM children the total is two to four times too large. A FrankenPHP server is
one process, so its threads' shared pages count once. The FPM and FrankenPHP
memory figures are therefore not comparable as printed. Measured again with each
process's private pages summed plus the shared pages once (an estimate: copy on
write pages count as private), 20 ms wait:

| setup | summed RSS | private + shared once |
|---|---:|---:|
| FPM classic, 48 children | 1,291 MB | 345 MB |
| FPM worker mode, 48 children | 1,667 MB | 696 MB |
| FPM async worker mode, 4 children x 32 | 159 MB | 94 MB |
| FrankenPHP worker mode, 48 threads | 178 MB | 177 MB (PSS) |
| FrankenPHP worker mode, 128 threads | 275 MB | 273 MB (PSS) |
| FrankenPHP async worker mode, 4 x 32 | 152 MB | 150 MB (PSS) |

Worker mode uses about twice the memory of classic because every child keeps its
booted application in memory between requests, where classic frees it after each
one. Async worker mode needs the fewest processes and the least memory of the FPM
modes.

## Not measured

Worker mode on a CPU-bound page (all rows are equal there), tail latency under
overload, a ReactPHP setup with its own worker supervisor, and any application
that is not this one page.
