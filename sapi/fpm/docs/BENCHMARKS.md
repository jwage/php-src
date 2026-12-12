# Benchmarks

One Symfony 7 page (Twig, 20 list items) that first waits 20 ms on Postgres
(`pg_sleep`), the shape of a request that spends most of its time on IO.
14 cores in one container, Postgres in a second container, `wrk -t4 -c128`,
12 s after a 4 s warm-up, PHP 8.7-dev (master), opcache on, Symfony `prod`.
FPM sits behind nginx (4 workers); FrankenPHP and ReactPHP are hit directly.
`rps` is requests per second, `p50`/`p99` are latency, `MB` is the total
resident memory of every PHP process.

|---|---|---:|---:|---:|---:|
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
this page reads nothing from the request after it waits, so it is not affected,
but a real Symfony application is not safe in async mode as it is.

## Not measured

Worker mode on a CPU-bound page (all rows are equal there), tail latency under
overload, a ReactPHP setup with its own worker supervisor, and any application
that is not this one page.
