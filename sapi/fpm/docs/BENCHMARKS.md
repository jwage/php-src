# Benchmarks

One Symfony 7 page (Twig, 20 list items) that first waits 20 ms on Postgres
(`pg_sleep`), the shape of a request that spends most of its time on IO.
14 cores in one container, Postgres in a second container, `wrk -t4 -c128`,
12 s after a 4 s warm-up, PHP 8.7-dev (master), opcache on, Symfony `prod`.
FPM sits behind nginx (4 workers); FrankenPHP and ReactPHP are hit directly.
`rps` is requests per second, `p50`/`p99` are latency, `MB` is the total
resident memory of every PHP process.

|---|---|---:|---:|---:|---:|


## How to read it

- A process that waits on IO serves one request at a time (classic, FPM
  worker, FrankenPHP worker): throughput is processes / 22 ms, so it grows only
  with more processes and more memory. FPM worker and FrankenPHP worker match
  within noise.
- Letting one process serve several requests while it waits (FPM async,

## Sweep: how the gain depends on the wait

Same page, same machine, with the database wait changed (`pg_sleep`). Classic
FPM uses persistent database connections here (the table above opens one per
request, which is why its 20 ms row is lower than this one). Requests per second.

| wait | classic 14 | classic 48 | FPM worker 14 | FPM async 14 x 16 | async / worker | async / classic 48 |
|---:|---:|---:|---:|---:|---:|---:|


- Worker and async use the same 14 processes, so "async / worker" isolates what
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

## Not measured

Worker mode on a CPU-bound page (all rows are equal there), tail latency under
overload, a ReactPHP setup with its own worker supervisor, and any application
that is not this one page.
