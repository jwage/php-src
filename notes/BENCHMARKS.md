# Benchmarks

> **Status 2026-12-14.** The measurements here were made on the earlier layout of this work (own IO hook, branch `fpm-async` before the rebuild on the API of pull request 23997). They have not been re-measured on the rebuilt stack. See `BRANCHES.md`.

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

**Direction, not exact figures.** The rows were measured in different runs, at different times, on a machine that was not always quiet, so they are not strictly apples to apples: the FPM and FrankenPHP tables in particular came from separate runs, and differences of a few percent are noise. The exact values are not the point at this stage. What the tables are meant to show is that changing the execution model, so that one process handles several requests at once and switches to another while a request waits for IO, gives a large gain in throughput over serving one request at a time.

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
the core IO hook of the earlier layout points at the loop and each request is a fiber. See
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

FrankenPHP has an async worker mode built on the same earlier IO hook design (a process wide handler) (a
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

## Cost when the feature is not used

What a PHP-FPM or CLI user pays who never sets `worker.script`: the same release
build with and without the patch set, both run in classic mode. Every hook the
patches add (the IO hook of the earlier layout, the offload calls, the request-state resets) is
present in the binary and takes its "no handler installed" branch.

Builds (14-core container, NTS, `-O2`, `--disable-debug`, opcache built in, the
extension set of `final-nts-rel`, identical `configure` line apart from the
prefix):

- base: upstream `a994c624f0` (`/build/base-rel`)
- ours: this branch, `fpm-async` (`/build/final-nts-rel`)

All the scripts are in [`bench/`](bench/), the raw output in `bench/results/`.
Each comparison alternates the two builds (the order flips on every iteration)
and pins the process with `taskset`. `nice` was refused inside the container, so
it was not used. The machine was otherwise idle (load below 2 before every run).

### Method and how to read the numbers

- `min` is the fastest run, `med` the median. "Paired" is the ratio ours / base
  of the two runs of the same iteration, averaged over the iterations, with the
  95 % confidence interval of that mean (`bench/stats.php`). A difference is
  called distinguishable from noise only when the interval excludes 0.
- The CPU of the container is not constant: `Zend/micro_bench.php` showed two
  speed modes (about 0.81 s and 1.24 s for the same binary, in runs a few
  seconds apart), which is why the medians and standard deviations of the
  micro-benchmarks are large and why the paired interval is wide. The `min`
  columns are the more stable ones.

### 1. Zend benchmarks (CPU-bound code, no hook is reached)

`sh bench/zb.sh bench.php 60`, `sh bench/zb.sh micro_bench.php 40` (seconds,
`Total` line of the script, one process on core 6).

| script | base min / med | ours min / med | paired ours / base (95 % CI) | runs |
|---|---:|---:|---:|---:|
| `Zend/bench.php`, set A | 0.155 / 0.195 | 0.155 / 0.162 | -0.6 % (-2.1 to +0.9) | 60 |
| `Zend/bench.php`, set B (earlier) | 0.155 / 0.158 | 0.156 / 0.160 | +0.5 % (-0.9 to +1.9) | 60 |
| `Zend/micro_bench.php`, set A | 0.811 / 0.824 | 0.811 / 0.823 | -2.0 % (-4.8 to +0.9) | 40 |
| `Zend/micro_bench.php`, set B (earlier) | 0.811 / 1.239 | 0.811 / 1.242 | +1.2 % (-3.5 to +6.0) | 40 |

The fastest run is identical in both builds in three of the four sets
(0.811 s twice, 0.155 s once). A first, smaller pass (30 and 10 runs) gave
`bench.php` min 0.138 against 0.135 and `micro_bench.php` min 0.912 against
0.920. No set excludes 0.

### 2. Streams and IO (hooks present, no handler)

`sh bench/iob.sh 15` runs `bench/io.php` (seconds per test; one process on cores
6 and 7; `gethostbyname` ran 1e6 calls, the others as named).

| test | base min / med | ours min / med | paired ours / base (95 % CI) |
|---|---:|---:|---:|
| `file_get_contents` of a 100 KB file x 1e5 | 0.4931 / 0.4967 | 0.4925 / 0.4957 | -0.5 % (-1.8 to +0.8) |
| `fopen` + `fread` 8 KB loop, 20,000 files | 0.1663 / 0.1685 | 0.1656 / 0.1695 | +0.2 % (-0.7 to +1.0) |
| `fwrite` 4 KB x 200,000 (to a file in `/tmp`) | 0.4381 / 0.4495 | 0.4418 / 0.4506 | -1.3 % (-4.4 to +2.0) |
| `flock` + unlock x 500,000 | 0.2198 / 0.2234 | 0.2205 / 0.2238 | -0.1 % (-0.9 to +0.7) |
| `usleep(0)` x 50,000 | 4.0578 / 4.1757 | 4.1592 / 4.1733 | +0.2 % (-0.2 to +0.7) |
| `gethostbyname('127.0.0.1')` x 1e6, first measurement | 0.4404 / 0.4486 | 0.4619 / 0.4753 | **+5.9 % (+4.4 to +7.5)** |
| `gethostbyname('127.0.0.1')` x 1e6, after the fix below | see `bench/results/ghbn.txt` | | **+0.1 % (-0.6 to +0.9)**, 24 pairs |
| `stream_socket_client` to a local server x 20,000 | 1.0648 / 2.1064 | 0.2510 / 1.2914 | not usable, see below |

- `gethostbyname` of a numeric address was the one place where the unused path
  cost more than 1 %: 449 ns against 475 ns per call (+27 ns). The cause was
  `php_network_gethostbyname()` (`main/network.c`, topic `io-streams`): the lookup
  went through a `php_ghbn_args` structure (a `NI_MAXHOST` name buffer plus a
  `hostent`, about 1.1 KB, zeroed and copied) and `php_offload_run_copy()` even when
  no handler is installed. The function now resolves in place when
  `php_io_wait_can_yield()` (now `php_io_can_yield()`) is false, which is what the code did before the
  patches. Re-measured with `bench/ghbn.sh` (1e6 calls per run, 24 pairs, builds
  alternated, cores 6 and 7, same machine and flags): paired ours / base +0.1 %
  (95 % CI -0.6 to +0.9) for the fixed build; the build without the fix measured in
  the same session gave +5.0 % (+4.2 to +5.8). A name that needs a real lookup
  costs thousands of times more than 27 ns either way.
- `stream_socket_client` x 20,000 is dominated by loopback connect retries: runs
  take 1.06 s, 2.06 s or 3.1 s (multiples of the one second SYN retransmit), with
  a 25 s pause between runs the pattern is the same for both builds. The only
  stable figure is the fastest run: 1.0629 s base, 1.0622 s ours (6 pairs,
  `bench/sockb.sh`, `bench/results/sock.txt`).

### 3. The Symfony page through nginx and FPM, classic mode

Same page and load as the tables above (`pg_sleep` 20 ms, `wrk -t4 -c128`, 4 s
warm-up then 12 s), nginx with 4 workers in front of `pm = static`,
`pm.max_children = 14`, classic mode (no `worker.script`), the same
`php-fpm.conf` and ini for both. Five rounds, the order alternating
(`sh bench/sfa.sh`, which calls `bench/cmp.sh`):

| build | requests per second, five rounds | median | min / max | p99 median | MB (private + shared once) |
|---|---|---:|---:|---:|---:|
| base | 584.8, 589.1, 545.0, 566.3, 568.2 | 568.2 | 545.0 / 589.1 | 247 ms | 152 |
| ours | 560.1, 559.6, 562.5, 585.1, 572.1 | 562.5 | 559.6 / 585.1 | 260 ms | 153 |

The median differs by -1.0 %; the round to round spread of one build is 7 %
(545 to 589), so this test cannot resolve a difference below about 4 %. The
p99 of the two builds also overlap (236 to 260 ms base, 240 to 281 ms ours).
Both builds answered every request with 200. (Classic here opens a database
connection per request, as in the first table.)

### 4. `php -n -r ''` start-up

`sh bench/cli-start.sh`: 2,000 runs per block, 5 alternating blocks, one core.
Milliseconds per run:

| build | blocks | median |
|---|---|---:|
| base | 10.31, 10.65, 10.42, 10.34, 10.33 | 10.34 |
| ours | 10.66, 10.81, 10.32, 10.37, 10.42 | 10.42 |

+0.8 % on the median, inside the 3 % spread between blocks of the same build.

### 5. Binary size

`ls -l` and `size` of `sapi/cli/php` and `sapi/fpm/php-fpm` (bytes):

| binary | file, base | file, ours | text, base | text, ours | data, base | data, ours |
|---|---:|---:|---:|---:|---:|---:|
| `php` | 29,319,736 | 29,404,632 (+0.29 %) | 25,290,031 | 25,395,565 (+0.42 %) | 1,918,488 | 1,923,016 |
| `php-fpm` | 29,337,016 | 29,361,184 (+0.08 %) | 25,268,374 | 25,410,204 (+0.56 %) | 1,901,088 | 1,906,096 |

### Verdict

In classic mode the unused path is not distinguishable from noise: for the CPU
benchmarks, `file_get_contents`, `fread`, `fwrite`, `flock`, `usleep`, the
Symfony page and CLI start-up every 95 % interval contains 0 and the observed
differences stay within about +-2 % (the Symfony test, about +-4 %). The one
measurable exception was a numeric `gethostbyname()` at +5.9 % (+4.4 to +7.5 %),
27 ns per call; it was fixed (in-place lookup when no handler can yield) and
re-measured at +0.1 % (-0.6 to +0.9 %). The binaries grow by 0.1 % to 0.3 % in file size.
The limits of this result: one 14-core machine inside a container, a noisy
timer (two speed modes were seen), builds from one compiler and one set of
extensions, and a resolution of about 2 % on the CPU benchmarks and 4 % on the
page.

## `worker.threads`

ZTS release build of this branch (`/build/final-zts-rel`, `worker.threads` is
ZTS only), same page, same load (`pg_sleep` 20 ms, `wrk -t4 -c128 --latency`,
4 s warm-up, 12 s), nginx with 4 workers, `pm = static`. Three rounds per row
(`sh bench/thr.sh`, which runs `bench/cmp.sh` with `THREADS=<n>`; the worker
script is `worker-thr.php`, the same loop as the other rows on
`php_worker_handle_request()`). "In flight" is children x threads x fibers per
thread. Requests per second and p99 are the median of the three rounds (the
range is in brackets for the rate); MB is private pages plus shared pages
counted once (see "About the memory column"); "OS threads" is every thread of
every `php-fpm` or `frankenphp` process, the PHP threads, the helper threads
(`worker.max_helper_threads`) and the main thread of each process.

| mode | children x threads x fibers | in flight | rps (range) | p50 | p99 | MB | OS threads |
|---|---|---:|---:|---:|---:|---:|---:|
| classic | 16 x 1 | 16 | 661 (660-671) | 190 ms | 233 ms | 178 | 17 |
| worker | 16 x 1 | 16 | 752 (745-754) | 169 ms | 197 ms | 302 | 17 |
| classic | 64 x 1 | 64 | 1,775 (1,656-1,778) | 70 ms | 158 ms | 637 | 65 |
| worker | 64 x 1 | 64 | 3,075 (3,053-3,079) | 41 ms | 45 ms | 1,096 | 65 |
| classic | 128 x 1 | 128 | 1,934 (1,831-2,010) | 62 ms | 180 ms | 1,241 | 129 |
| worker | 128 x 1 | 128 | 6,081 (6,059-6,111) | 21 ms | 26 ms | 2,151 | 129 |
| async worker, one thread | 4 x 1 x 32 | 128 | 6,110 (6,020-6,116) | 21 ms | 23 ms | 109 | 21 |
| worker, threads, no fibers | 4 x 4 x 1 | 16 | 754 (753-755) | 169 ms | 174 ms | 213 | 21 |
| async worker, threads | 4 x 4 x 8 | 128 | 6,120 (6,098-6,122) | 21 ms | 23 ms | 223 | 37 |
| async worker, threads | 2 x 8 x 8 | 128 | 6,089 (6,068-6,121) | 21 ms | 25 ms | 205 | 27 |
| async worker, threads | 1 x 16 x 8 | 128 | 6,112 (6,096-6,115) | 21 ms | 23 ms | 196 | 22 |
| async worker, threads | 1 x 64 x 8 | 512 | 5,783 (5,443-5,846) | 21 ms | 53 ms | 636 | 70 |
| worker, threads, no fibers | 1 x 128 x 1 | 128 | 5,995 (5,984-5,996) | 21 ms | 30 ms | 1,161 | 130 |

Compared with FrankenPHP on the same machine, page and load (re-run in this
session with `sh bench/fr.sh`: `frankenphp` v2.11.9 for the worker rows and
`frankenphp-async` for the async row, both the binaries already in the container;
three rounds each):

| server | threads x fibers | rps (range) | p50 | p99 | MB | OS threads |
|---|---|---:|---:|---:|---:|---:|
| FrankenPHP worker | 128 x 1 | 5,965 (5,896-5,971) | 21 ms | 25 ms | 273 | 169 to 222 |
| FrankenPHP async worker | 4 x 32 | 6,099 (6,075-6,109) | 21 ms | 23 ms | 153 | 68 to 74 |

The earlier figures in "Threads against fibers" (5.6k rps and 270 MB for 128
threads, 5.4k rps and 144 MB for the async row) came from another run of the
harness on a different build; the new rows are higher on both servers, so
compare servers only within a table.

What the rows show:

- At 20 ms and 128 connections, every row that has about 128 requests in flight
  and enough CPU reaches 6.0k to 6.1k requests per second, the limit of the
  machine (wrk, nginx and PHP share the 14 cores): 128 worker processes, 4 x 32
  fibers in one thread each, and 1 to 4 children with 4 to 16 threads and 8 fibers.
  What differs is the cost of getting there: 2,151 MB for 128 worker processes,
  1,161 MB for 128 threads without fibers, 196 to 223 MB for 16 threads with 8
  fibers each, 109 MB for 4 single-threaded children with 32 fibers.
- Memory follows the number of booted copies of the application more than the
  number of requests in flight: one copy per thread, about 9 to 10 MB each at 64
  and 128 threads (636 and 1,161 MB), about 12 MB at 16 threads (196 MB), against
  27 MB per copy for the four single-threaded async children (109 MB; each holds
  32 requests). Threads share the opcache and the code of one process; they do
  not share the booted kernel.
- `worker.threads` does not beat fibers on this page: the 4 x 1 x 32 row
  (4 booted copies) is as fast as 16 threads and uses about half the memory. It
  matters when the CPU work of requests, not their waiting, is what limits a
  child, which this page is not.
- 1 x 64 x 8 allows 512 requests in flight, but wrk opens only 128 connections.
  Its rate is 5 % below the other rows and its p99 is higher (53 ms, 37 to 88 ms
  between rounds); the cause was not investigated.
- Without fibers, 16 workers are one request at a time each: 4 x 4 x 1 and
  16 x 1 are the same rate (754 and 752) whether the 16 are processes or threads;
  threads use less memory (213 against 302 MB).
- Classic mode with 64 and 128 children returned non-2xx responses: 4,984, 235
  and 14 for 64 children in the three rounds, 10,842, 5,524 and 2,801 for 128
  (about 23 % and 45 % of the requests of the first round). Classic opens a database
  connection per request, and at about 1,800 to 2,000 requests per second that is
  more connections to one destination than the ephemeral port range (28,000
  ports, 60 s in `TIME_WAIT`, 38,000 sockets in `TIME_WAIT` seen after the
  runs) can hold; the errors fall in later rounds as the sockets from the
  previous row expire. The cause was inferred from this and not isolated (a
  clean repeat after a pause gave no errors, one right after the previous run
  gave 42), so the rps and p99 of those two classic rows include some failed
  requests. No other row returned a non-2xx response or a socket error.
- No child crashed or restarted in any run: the pool log of every run had no
  line mentioning a signal, an exit or an error.

Caveats: one 14-core machine inside a container, the database in a second
container, the load generator on the same machine as the servers, so every
row near 6,000 requests per second is limited by the shared CPU and the rows
there are tied. Three rounds per row; ranges are shown instead of a deviation.
The classic and worker rows use the ZTS build with `worker.threads` unset, the
rows of the first tables use the NTS build; do not mix the two tables. The
"OS threads" count of a pool includes the helper threads of each child.

## Unused path: the results as they stand (2026-12-13)

Release NTS `-O2`, the integrated series (`fpm-async`, built before the three commits of
2026-12-13 listed below) against upstream `a994c624f0`, one 14-core container, alternating
runs, paired ratio ours / base with the 95 % interval:

| measurement | ours / base | 95 % interval | distinguishable from noise |
|---|---:|---|---|
| `Zend/bench.php`, two sets, 60 runs each | -0.6 %, +0.5 % | -2.1 to +0.9, -0.9 to +1.9 | no |
| `Zend/micro_bench.php`, two sets, 40 runs each | -2.0 %, +1.2 % | -4.8 to +0.9, -3.5 to +6.0 | no |
| `file_get_contents`, `fread`, `fwrite`, `flock`, `usleep(0)` | -1.3 % to +0.2 % | each contains 0 | no |
| numeric `gethostbyname()`, first build | +5.9 % | +4.4 to +7.5 | yes, 27 ns per call; fixed |
| numeric `gethostbyname()`, after the fix, 24 pairs | +0.1 % | -0.6 to +0.9 | no |
| Symfony page, nginx and FPM, classic mode, 5 rounds | -1.0 % (median) | spread 7 % between rounds | resolves about 4 % |
| `php -n -r ''` start-up | +0.8 % (median) | spread 3 % between blocks | no |
| binary size, `php` / `php-fpm` | +0.29 % / +0.08 % (file) | | text +0.42 % / +0.56 % |

Limits: one container, a timer with two speed modes, one compiler, one extension set; the
results are not split per piece of the series.

## What has not been measured

- **The unused path on ZTS.** Every number above is NTS. The ZTS rows elsewhere in this file
  are worker rows, not a comparison with the base.
- **The tips after the benchmark build.** Three commits landed afterwards and were not
  re-measured: the ThreadSanitizer annotation in `Zend/zend_fibers.c` (compiled only under
  `__SANITIZE_THREAD__`), the relaxed-atomic lazy page size in the same file (executes once
  per fiber creation), and the relaxed-atomic read of the `preadv2` flag in
  `plain_wrapper.c` (on the plain file read path). All three are expected to be small; none
  is measured.
- **Isolation cost under load.** The price of suspending and resuming a request (the loop
  over the registry entries at every switch) is not isolated: not per switch, not as a
  function of the number of registered entries, not with many requests in flight. The
  throughput rows include it but do not separate it.
- **Threads under load.** `worker.threads` was measured on one IO-bound page only (the
  `worker.threads` section above). Not measured: a CPU-bound page, overload and tail latency,
  the cost of every thread of every child polling one listening socket (the wake-up on a new
  connection), thread counts beyond one 14-core machine, ThreadSanitizer or JIT under real
  load.
- Worker mode on a CPU-bound page (all rows are equal there), a hello-world request, and any
  application that is not this one page.
- JIT: the worker tests ran with `opcache.jit` tracing and function on an NTS debug build, a
  correctness run; no JIT benchmark.
- macOS, BSD, Windows; musl.
- Third-party extensions (xdebug, New Relic, pcov, Swoole) loaded.
- A ReactPHP setup with its own worker supervisor.
- Known defect that affects a measurement: with `worker.concurrency` above 1, `pm = ondemand`
  and `pm = dynamic` do not reap or trim idle children (see `rfc/04-fpm-worker-mode.md`). The
  `worker.threads` rows use `pm = static` and are not affected; the process manager setting
  of the other tables is not recorded in this file, so whether they are affected is not
  stated.
