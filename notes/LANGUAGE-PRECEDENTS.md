# Precedents in other languages and servers for cooperative IO and per-task state

This document surveys how other languages, runtimes and application servers provide cooperative or concurrent IO. It is reference material for a PHP design made of: a core IO wait hook consulted by blocking core calls, a helper-thread pool for calls that cannot yield, a per-request-state registry, a SAPI worker mode running one Fiber per request on a scheduler, and optional ZTS threads with one scheduler each. The design adds no new userland async API.

Labels: **[V]** verified by reading the cited source; **[U]** unverified (recalled, not opened); **[I]** inference about this design. Every claim is [V] or marked [U]/[I]. Sources are listed at the end.

## Summary of findings

- Colored systems mark suspension in syntax or types (JavaScript, Python asyncio, C#, Rust, Kotlin, Swift). Colorless systems suspend the current stack from ordinary blocking-looking calls (Go, Erlang, Java virtual threads, Ruby Fiber Scheduler, gevent, Crystal, OpenResty, Perl Coro, OCaml 5). This design is colorless.
- In colorless systems the scheduler was not the hard part. The hard parts were coverage of blocking operations, operations that cannot reach the hook (native code, file IO, DNS), and state that was implicitly per-thread.
- Systems with per-task state converge on an explicit context object: contextvars, ExecutionContext/AsyncLocal, AsyncLocalStorage, Ruby Fiber storage, Java ScopedValue, Swift task-locals, `ngx.ctx`, Kotlin CoroutineContext, Go `context.Context` [V].
- Operations with no non-blocking OS form go to a helper pool or the scheduler is compensated: libuv, asyncio executors, tokio `spawn_blocking`, Kotlin `Dispatchers.IO`, Java carrier compensation, Ruby `blocking_operation_wait`, OpenResty `ngx.run_worker_thread` [V].
- Every design has a "cannot suspend here" case and handles native code by per-call or per-module opt-in: Java native-frame pinning, Ruby `RB_NOGVL_OFFLOAD_SAFE`, Erlang dirty NIF flags, Python `Py_mod_gil_not_used` and isolated-interpreter import restrictions [V].
- Rollouts were gradual and opt-in, and coverage kept growing for years (Ruby hooks 3.0 to 4.1) [V].

## Comparison

| Language | Model | Colored? | Stdlib cooperative? | State isolation | Native-blocking story | Threads | Accepted how / when |
|---|---|---|---|---|---|---|---|
| Ruby 3.0+ | Fiber Scheduler hooks; loop in a gem [V] | No | IO, sleep, Mutex/Queue, join; DNS and timeout 3.1; select 3.2 [V] | Fiber storage (3.2); fiber-local `Thread.current[]`; Rails `isolation_level` [V] | `RB_NOGVL_OFFLOAD_SAFE` + `blocking_operation_wait` (3.4); else blocks [V] | GVL; scheduler per thread [V] | Feature #16786, Apr to Dec 2020, "for experimentation" [V] |
| Java 21+ | Virtual threads on carrier pool [V] | No | JDK IO, locks, reflection reworked [V] | ThreadLocal works; ScopedValue final in 25 [V] | Native frames pin; FS ops compensate; synchronized fixed in 24 [V] | Parallel carriers [V] | JEP 444 final in 21; previews 19, 20 [V] |
| Python asyncio | Loop + coroutines [V] | Yes | No; executors [V] | contextvars [V] | Executor threads [V] | GIL; free-threaded opt-in 3.13 [V] | PEP 3156 (2012); PEP 492, 3.5 [V] |
| Python gevent | Greenlets + monkey patching [V] | No | After `patch_all()` only [V] | patched contextvars [V] | C-extension sockets unpatched [U] | multiprocessing can hang [V] | Third party [U] |
| Node.js | Loop + promises (libuv) [V] | Yes | No; fs/DNS on pool [V] | AsyncLocalStorage [V] | libuv pool [V] | cluster [V]; worker_threads [U] | Stable 16.4 [V] |
| Go | G/M/P, netpoller [V] | No | Yes | Explicit `context.Context` [V] | P handed off on syscall [V] | M:N [V] | Day one [U] |
| BEAM | Processes, reductions [U] | No | Yes | Process heap [U] | Dirty NIF classes, 1 ms rule [V] | Scheduler per core [U] | Original design [U] |
| C# / .NET | async/await [U] | Yes | Sync and async variants [U] | ExecutionContext, AsyncLocal [V] | Thread pool [U] | Real threads [U] | C# 5 [U] |
| Rust | Futures, external runtime [V] | Yes | No [V] | tokio `task_local!` [V] | `spawn_blocking` [V] | Runtime-defined [U] | RFC 2394 (2018) [V] |
| Kotlin | `suspend` + dispatchers [V] | Yes | No | CoroutineContext, ThreadContextElement [V] | `Dispatchers.IO` [V] | Dispatcher pools [V] | 1.3 (2018) [U] |
| Swift | async/await, actors [V] | Yes | No | `@TaskLocal`, scoped [V] | Executors [U] | Cooperative pool [U] | Swift 5.5 [V] |
| OpenResty | Cosockets on nginx loop [V] | No | Cosocket API only; off in some phases [V] | `ngx.ctx` [V] | `ngx.run_worker_thread`, experimental [V] | Process per worker [U] | Original design [U] |
| Perl Coro | Interpreter coroutines + AnyEvent [V] | No | Coro-aware modules [V] | Per-coro globals [V] | `unblock_sub`; first thread only [V] | First thread only [V] | CPAN [V] |
| Crystal | Fibers + event loop [V] | No | Yes [V] | Per fiber [U] | Isolated execution context [V] | Execution contexts, parallelism opt-in [V] | Language design [U] |
| OCaml 5 | Effects, domains; Eio [V] | No | Via Eio [V] | Eio fiber context [U] | `Domain_manager.run` [V] | Domains = OS threads [V] | OCaml 5 [U] |
| Zig 0.16 | Explicit `Io` value [V] | No | Given an `Io` [V] | Explicit passing [V] | `Io.Threaded` default [V] | Threaded impl. [V] | std redesign [V] |
| Swoole / OpenSwoole | Runtime hooks (extension) [V] | No | php_stream, curl, some PDO; lists differ [V] | Per coroutine [U] | Unhooked libraries block [V] | Server processes [U] | Extension [V] |
| Falcon (Ruby) | Fiber per request on `async` [V] | No | Via `async` [V] | Rails `isolation_level = :fiber` [V] | [U] | Multi-process [V] | Gem [V] |
| Puma / Unicorn / gunicorn / uWSGI / Passenger | Thread pool / prefork / worker types / gevent / process or thread [V] | n/a | n/a | Per thread or process [V] | n/a | Processes (+threads) [V] | n/a |
| PHP today | Fibers + userland loops [V] | No | No | None | Blocks the process | ZTS | Fibers in 8.1 [V] |

## Ruby: Fiber Scheduler (closest precedent)

Ruby 3.0 added a per-thread scheduler consulted when a non-blocking fiber would block; core defines the interface and implementations come from gems such as `async` [V: ruby 3.0 release news; Fiber docs]. With no scheduler set, blocking and non-blocking fibers behave identically [V: Fiber docs].

Hook list and the release that added each [V: master `Fiber::Scheduler` docs; NEWS 3.0 to 4.1]:

| Hook | Purpose | Added |
|---|---|---|
| `block`, `unblock` | Mutex, Queue, ConditionVariable, Thread#join park and wake a fiber; run with interrupts masked | 3.0 |
| `kernel_sleep`, `io_wait`, `fiber` | sleep; wait for readiness; implements `Fiber.schedule` | 3.0 |
| `address_resolve`, `timeout_after` | DNS lookups; `Timeout.timeout` (interrupts only at non-blocking operations) | 3.1 |
| `io_read`, `io_write` | One IO::Buffer read/write, returns length or -errno | 3.1 |
| `io_select` | `IO.select` | 3.2 |
| `blocking_operation_wait` | Run an offload-safe blocking C call on a thread or pool; optional | 3.4 |
| `fiber_interrupt` | Interrupt a blocked fiber with an exception, first use closing an IO another fiber waits on | 4.0; required as of 4.1 |
| `yield`, `io_close` (reintroduced), `io_write` on buffer flush | Let the scheduler continue when signal exceptions are disabled; IO closed; flush | 4.0 |
`process_wait` is optional, `io_pread`/`io_pwrite` exist in 3.4 docs (first release not found) [V]. Mandatory on master: `block`, `unblock`, `kernel_sleep`, `io_wait`, `fiber_interrupt`; the 3.4 docs said all hooks were mandatory unless specified [V].

Blocking C extensions: Ruby core did not make them cooperative. Feature #20876 (shipped 3.4) added the flag `RB_NOGVL_OFFLOAD_SAFE` for `rb_nogvl`: the extension author declares the function safe to run on another thread; with a scheduler present core hands it to `blocking_operation_wait`, otherwise core runs it itself. The header says not to set the flag when the function depends on thread-local or thread-specific data [V: bug #20876; `thread.h`]. During the original proposal a contributor warned that covering all blocking behavior touches much core C code and risks bugs with C extensions in a multi-fiber context [V: bug #16786].

Proposal history: proposed 2020-04-14, accepted by the language creator "for experimentation" 2020-05-14, closed as implemented 2020-12-06; objections covered API surface, fd versus IO objects, fiber-aware Mutex (made per-fiber in 3.0, #16792), naming, predictability of switches [V: bug #16786; NEWS 3.0].

State: `Thread.current[]` is fiber-local, `thread_variable_get` thread-wide [V: Thread docs]. Fiber storage (3.2, #19078) is inherited by copy when a fiber is created and is recommended for request ids, pools and config [V: NEWS 3.2]. Rails `config.active_support.isolation_level` (`:thread` default, `:fiber` for fiber servers such as Falcon) selects the locality of most Rails internal state [V: Rails configuring guide].

## Java: virtual threads (closest design analogue)

Virtual threads (JEP 444, final in JDK 21 after previews in 19 and 20) are heap-stack threads mounted on carrier threads by a ForkJoinPool; blocking java.* operations suspend them via non-blocking OS calls. The JEP rejects both keeping async APIs and adding async/await, citing a split API world and loss of debugger, profiler and stack-trace context [V: JEP 444]. `LockSupport.park` is the single suspension primitive; java.net, java.nio.channels, java.io, reflection and address resolution were reworked to avoid pinning [V: JEP 444]. Operations that cannot unmount (the JEP names many filesystem operations and `Object.wait()`) block the carrier and the scheduler is compensated by temporarily adding parallelism, tunable via `jdk.virtualThreadScheduler.maxPoolSize`; pinned cases are not compensated [V: JEP 444].

Pinning history [V: JEP 444, JEP 491]:
- Before JDK 24, a virtual thread pinned inside `synchronized` (the JVM recorded the carrier, not the virtual thread, as monitor owner) and while in a native method or foreign function. Contended monitor entry and `Object.wait()` also blocked the carrier.
- JDK 24 (JEP 491) made monitors per virtual thread, so blocking in or on a monitor unmounts; "nearly all" synchronized pinning is gone and ReentrantLock migration is no longer needed.
- Still pinned after JDK 24: native code that calls back into Java which then blocks (native method or FFM API), blocking during class loading for symbolic reference resolution, blocking in a class initializer, and waiting for another thread's class initialization. The JEP expects these to be rare.
- Diagnostics: the JFR event `jdk.VirtualThreadPinned` (on by default, 20 ms threshold) is kept and enhanced in 24 to report the pin reason and carrier. The system property `jdk.tracePinnedThreads` existed in JDK 21 to 23 and was removed in 24 because printing traces inside critical code was problematic [V].

State: ThreadLocal works unchanged on virtual threads; the JEP warns against pooling expensive objects in it. ScopedValue (JEP 506, final in JDK 25) is immutable, scoped, inherited by child threads in structured concurrency, and explicitly not a replacement mandate for ThreadLocal [V: JEP 444, JEP 506]. StructuredTaskScope is still a preview in Java SE 25 [V: Oracle JDK 25 documentation].

## Python

asyncio (PEP 3156, 2012) uses an event loop with explicit coroutines; PEP 492 (Python 3.5) added `async`/`await` with the goal of a model as close to synchronous as possible [V]. Blocking calls use `run_in_executor` or `asyncio.to_thread`; there is no async file IO and `getaddrinfo` shares the default pool [V]. Debug mode logs callbacks slower than 100 ms by default [V].

`contextvars` (PEP 567): each Task copies the context at creation; `call_soon` accepts `context=`; generators are not covered; contexts do not pickle across processes [V].

gevent patches socket, time, select, os, signal, subprocess, threading, queue, contextvars and ssl in place; it must patch early on the main thread, and multiprocessing queues can hang after patching [V: gevent.monkey docs]. It never entered CPython [U].

PEP 703 (free threading) was accepted 2023-10-24 on condition of gradual rollout; extensions opt in with `Py_mod_gil_not_used` or loading re-enables the GIL with a warning [V]. PEP 684 (per-interpreter GIL, 3.12) adds a strict-extensions mode in which importing a module that does not explicitly declare isolation support fails; the PEP notes this may frustrate users at first [V]. PEP 734 (3.14) adds a stdlib `interpreters` module in which interpreters share objects only through explicit mechanisms such as queues [V].

## Node.js, Deno, Bun

One loop thread (libuv); network IO is non-blocking; file system, DNS and `uv_queue_work` use a small global thread pool [V: libuv design docs]. `AsyncLocalStorage` (stable since v16.4) loses context through callback APIs and custom thenables, runs EventEmitter listeners in the emitter's context unless bound, and `enterWith` can leak [V: Node docs]. Bun implements AsyncLocalStorage but stubs the `createHook` family [V: Bun docs]; Deno lists AsyncLocalStorage under its Node-compatible API [V: Deno docs].

## Go

Goroutines (G) run on threads (M) holding a processor (P); a syscall-blocked M releases its P [V: runtime HACKING]. The runtime has an integrated network poller (epoll, kqueue, and others) [V: `netpoll.go`]. Go 1.14 added asynchronous preemption so loops without calls cannot stall the scheduler or GC, at the cost of more signals reaching programs [V: Go 1.14 notes]. Request data travels in an explicit `context.Context`, passed as the first parameter and not stored in structs [V: `context` package docs]. Colorlessness was a property of the whole runtime and standard library [I].

## Erlang / Elixir (BEAM)

Native functions run as a direct extension of the VM with no preemption or memory protection; a well-behaved NIF returns within about one millisecond; longer work is split into chunks or declared a dirty NIF classified CPU-bound or IO-bound and run on separate dirty schedulers; misclassifying CPU work as IO can starve ordinary schedulers [V: OTP `erl_nif` documentation]. Process isolation and reduction-based preemption: [U].

## C# / .NET

`ExecutionContext` flows logical-thread state across async points (`Capture`, `Run`, `SuppressFlow`); a context associated with one thread cannot be set on another without copying; the synchronization context does not flow with it in .NET Core. `AsyncLocal<T>` is ambient data local to an asynchronous control flow with optional change notifications [V: Microsoft Learn]. ASP.NET Core does not publish its own SynchronizationContext, unlike classic ASP.NET [V: .NET blog ConfigureAwait FAQ].

## Rust

Futures are inert state machines; Rust ships no runtime, runtimes are crates [V: async book]. RFC 2394 records that a green-threading runtime existed before 1.0 and was removed shortly before 1.0 because it affected every program [V]. Blocking work goes through `tokio::task::spawn_blocking`, which runs on a capped blocking pool where long tasks reduce capacity [V: tokio docs]; task data uses `task_local!` [V]. `async-std` is discontinued in favor of `smol` [V: its README].

## Kotlin

`suspend` functions are a language feature callable only from other suspend functions; coroutines suspend rather than block threads [V]. `Dispatchers.IO` offloads blocking IO to a shared elastic pool (default limit the larger of 64 or core count) [V]. `CoroutineContext` holds the Job and dispatcher, is inherited by children, and parent cancellation cancels children [V]. `ThreadContextElement` installs thread-local state each time a coroutine resumes on a thread and restores it on suspend; `ThreadLocal.asContextElement()` bridges existing thread-locals [V].

## Swift

Structured concurrency and task-local values are "Implemented (Swift 5.5)" (SE-0304, SE-0311). Task-locals cannot be set, only bound for a scope with `withValue`; child tasks inherit, bindings cannot outlive the task, detached tasks do not inherit, and lookup costs more than a static property [V: SE-0311].

## OpenResty, Perl, Crystal, OCaml, Zig

- OpenResty: Lua code can be fully non-blocking on network IO when it uses the module's cosocket-based API; cosockets are disabled in `set_by_lua`, `log_by_lua`, header and body filters, and currently in `init_by_lua` and `init_worker_by_lua`, with a zero-delay timer as the documented workaround. `ngx.ctx` has request lifetime. `ngx.run_worker_thread` runs CPU, file IO and blocking C work in a nginx worker thread pool (experimental, Linux only, restricted API) [V: lua-nginx-module README].
- Perl: AnyEvent is a uniform facade over event loops. Coro gives each coroutine its own call chain, lexicals and key globals; per-coro changes to globals such as `$/` must be reverted with `local`; blocking inside event callbacks is unsafe; Coro is not ithreads-safe and should be used only from the first thread, per-thread schedulers not being supported [V: Coro and AnyEvent POD].
- Crystal: fibers are cooperative on an event loop; default is one fiber at a time with parallelism opt-in [V]. `Fiber::ExecutionContext` offers Concurrent (a blocking fiber blocks its whole thread), Parallel (work stealing) and Isolated (one fiber on a dedicated thread) contexts; a fiber never moves between contexts [V: Crystal source; 1.15 release post]. Current status of the older `preview_mt` flag: [U].
- OCaml 5: effect handlers give direct-style concurrency; domains map one to one to OS threads; Eio builds direct-style IO on effects, can use io_uring, and runs blocking work in another domain through `Domain_manager.run` while other fibers continue [V: OCaml manual 5.3, Eio README].
- Zig 0.16: IO takes an explicit `Io` interface; `io.async` permits overlap and `io.concurrent` requires it and may fail with `error.ConcurrencyUnavailable` [V: release notes, partly read].

## PHP-side precedents

- Fibers (8.1) suspend from any depth, including inside `array_map` and Iterator callbacks, and include no scheduler [V: php.net manual].
- Swoole and OpenSwoole runtime hooks intercept PHP stream, curl and some PDO calls inside coroutines. OpenSwoole documents coroutine support for phpredis, mysqlnd PDO and MySQLi, file IO, `stream_socket_client`, `fsockopen`, libcurl, and no support for libmysqlclient, mongo-c-client, pdo_pgsql, pdo_oci, pdo_odbc, pdo_firebird, php-amqp. The Swoole manual's flag list includes `SWOOLE_HOOK_PDO_PGSQL`, so the two projects differ [V: OpenSwoole docs; php.net Swoole manual].
- FrankenPHP worker mode resets superglobals, output and session per request and does not reset statics, globals, `ini_set` changes, default stream context, timezone, `chdir`, error handlers, `error_get_last`, libxml errors, `strtok` state, `mt_rand` state, `umask` or `setlocale`; documented pitfalls include state counters, leaked credentials and shutdown functions running only at worker stop [V: FrankenPHP worker docs].

## Application servers

- Puma: threaded server with a reactor that buffers incoming requests so slow clients do not hold threads; cluster mode forks worker processes sharing memory by copy-on-write [V].
- Unicorn: prefork with no threads, one request per worker, blocking client IO, relies on a buffering proxy, `preload_app` with a copy-on-write-friendly GC, SIGKILL on timeout [V].
- gunicorn: arbiter plus workers of type sync, gthread, ASGI, gevent or tornado; the gevent worker "may require patches" for some libraries (psycopg example) and is incompatible with code relying on blocking behavior [V].
- uWSGI: gevent loop engine selected with `--gevent N`; incompatible with uWSGI's own threads option; mixing uWSGI's async API with gevent's is forbidden; `lazy-apps` loads the app per worker instead of in the master [V].
- Passenger: direct versus smart spawning (preloader process plus fork, copy-on-write; reconnect shared sockets in a post-fork hook); `process` versus `thread` concurrency model, the latter possibly incompatible with non-thread-safe apps and Enterprise-only [V].
- Falcon: multi-process, multi-fiber Rack server on `async`; each request runs in a lightweight fiber and can block on upstream requests without stalling the process [V].
- mod_php and php-fpm process models: [U].

## What a reviewer will compare us to

Similarity / difference / link.

- Ruby Fiber Scheduler: core hooks called when a non-blocking fiber would block, loop outside core, per-thread scheduler / Ruby exposes a public scheduler interface and `Fiber.schedule`; we add no userland API / https://docs.ruby-lang.org/en/master/Fiber/Scheduler.html
- Ruby `blocking_operation_wait`: core offers blocking C work to a pool, extensions declare offload safety / ours is a core pool plus a capability flag / https://bugs.ruby-lang.org/issues/20876
- Ruby Fiber storage and Rails isolation level: explicit per-fiber inherited state and an isolation switch / ours covers existing globals through a registry / https://guides.rubyonrails.org/configuring.html
- Java virtual threads: unchanged blocking code scales, hooks inside core IO, pinning with diagnostics / JVM owns scheduling and ThreadLocal keeps working, PHP needs a registry for globals / https://openjdk.org/jeps/444 , https://openjdk.org/jeps/491
- Java ScopedValue: scoped inherited per-task context / ours is mutable and reset at request end / https://openjdk.org/jeps/506
- Go: colorless with netpoller and thread handoff / owned runtime from day one, async preemption; we retrofit and let CPU-bound work run to completion / https://go.dev/doc/go1.14
- gevent: colorless via patching / external, ordering-sensitive patching versus our core hook / https://www.gevent.org/api/gevent.monkey.html
- Swoole/OpenSwoole: PHP hooks for stream, curl, PDO inside coroutines / separate extension and server with per-library gaps; ours is core with no new API / https://openswoole.com/docs/modules/swoole-runtime-flags
- asyncio and PEP 492: colored alternative with executors / we avoid duplicated APIs but need the same helper threads / https://peps.python.org/pep-0492/
- contextvars: per-task copy of state / ours is created and reset by the SAPI per request / https://peps.python.org/pep-0567/
- PEP 703, 684, 734: opt-in extension flags and gradual rollout / ours applies opt-in to suspend safety and registry participation / https://peps.python.org/pep-0684/
- Node and libuv: pool for fs and DNS, ALS context with documented loss cases / colored; their loss cases are our callback-propagation checklist / https://nodejs.org/api/async_context.html
- Erlang dirty NIFs: extension classifies blocking work and the runtime offloads / isolation is structural there / https://github.com/erlang/otp/blob/master/erts/doc/references/erl_nif.md
- .NET ExecutionContext: flowing state is separate from scheduling / ours has no flow across awaits / https://learn.microsoft.com/en-us/dotnet/api/system.threading.executioncontext
- Rust: opt-in after rejecting a built-in runtime on cost grounds / no hidden scheduler at all / https://github.com/rust-lang/rfcs/blob/master/text/2394-async_await.md
- Kotlin: ThreadContextElement swaps thread-local state at resume and suspend / language-level colored feature / https://kotlinlang.org/api/kotlinx.coroutines/kotlinx-coroutines-core/kotlinx.coroutines/-thread-context-element/
- Swift task-locals: scoped binding, no set / relies on compile-time ownership, PHP verifies at runtime / https://github.com/swiftlang/swift-evolution/blob/main/proposals/0311-task-locals.md
- OpenResty: per-request ctx, transparent cosockets, phases where yielding is disabled, worker thread pool / needs cosocket libraries / https://github.com/openresty/lua-nginx-module
- Perl Coro: interpreter-level coroutines swapping globals, first-thread-only / ours adds optional per-thread schedulers / https://metacpan.org/pod/Coro
- Crystal execution contexts: Concurrent, Parallel and Isolated scheduler groups, fibers do not migrate / maps onto per-thread schedulers and helper threads / https://github.com/crystal-lang/crystal/blob/master/src/fiber/execution_context.cr
- OCaml Eio: direct-style IO with effects, blocking work in another domain / exposes its own API / https://github.com/ocaml-multicore/eio
- Zig `Io`: explicit interface separating may-overlap from must-overlap / ours is implicit / https://ziglang.org/download/0.16.0/release-notes.html
- Falcon: fiber per request in a multi-process Rack server / needs gem loop and per-library compatibility; ours is in core / https://socketry.github.io/falcon/
- Puma, Unicorn, gunicorn, uWSGI, Passenger: the worker-model menu, preload versus lazy, post-fork hooks / ours adds a fiber-per-request model to the menu / https://github.com/puma/puma/blob/master/docs/architecture.md , https://yhbt.net/unicorn/DESIGN.html , https://gunicorn.org/design/ , https://uwsgi-docs.readthedocs.io/en/latest/Gevent.html , https://www.phusionpassenger.com/library/indepth/ruby/spawn_methods/
- FrankenPHP worker mode: persistent PHP worker with a documented not-reset list / sequential per thread, ours interleaves requests, so state must be per request / https://frankenphp.dev/docs/worker/

## Lessons [I]

Arguments with precedent:
1. Existing blocking code made cooperative without new syntax: Java, Go, Ruby, gevent and Swoole as demand evidence, OpenResty, Crystal.
2. A core hook is more robust than external patching (gevent ordering and coverage limits [V]); Ruby put the interface in core and the loop outside.
3. A helper thread pool for unavoidable blocking is universal [V].
4. Per-task context objects are universal; Kotlin's ThreadContextElement shows how to swap legacy thread-local state around suspension [V].
5. Opt-in rollout with per-extension or per-call declarations (PEP 703/684, Ruby OFFLOAD_SAFE, BEAM dirty flags) [V].
6. FrankenPHP's not-reset list is an inventory of what a registry must cover [V].

Pitfalls to address:
1. Publish hooked and not-hooked lists; Ruby needed 3.1 for DNS and timeouts, 3.2 for select, 4.0 for interrupts [V].
2. Provide a fallback and a diagnostic that reports why a region cannot suspend; Java's diagnostics report the reason and carrier, and the trace flag was dropped because printing inside critical code was problematic [V].
3. Locks held across suspension: Ruby made Mutex per-fiber in 3.0 [V]; PHP analogues include `flock`, session locks, semaphores [I].
4. Code relying on "nothing else runs during my IO" now interleaves [I].
5. Pick one isolation unit; Ruby's fiber-local `Thread.current[]` needed a Rails setting [V].
6. Define propagation to helper threads and callbacks (asyncio copies context [V]; Node loses it across callbacks [V]; Ruby warns not to offload thread-specific functions [V]).
7. Native extensions: precedents offload, opt in, or leave them blocking [V].
8. Cancellation: Ruby's `timeout_after` only interrupts at non-blocking operations and `fiber_interrupt` arrived in 4.0 and became required in 4.1 [V]; mask interrupts while the scheduler runs [V].
9. Cooperative scheduling cannot preempt CPU-bound code; Go added asynchronous preemption in 1.14 [V]; document that such requests run to completion [I].
10. Parallel schedulers are a separate, harder step: Perl Coro is first-thread-only, Python free-threading was gradual, Ruby 3.3's M:N thread scheduler was flagged as possibly incompatible with C extensions, Crystal needed execution contexts [V]; keep ZTS schedulers optional.
11. Operators expect a preload versus per-worker switch and post-fork hooks to reopen connections; define how a timeout kill works when one worker holds many requests [I].

## Sources

Opened and cited:
- Ruby: https://www.ruby-lang.org/en/news/2020/12/25/ruby-3-0-0-released/ ; https://docs.ruby-lang.org/en/master/Fiber/Scheduler.html ; https://docs.ruby-lang.org/en/3.4/Fiber/Scheduler.html ; https://docs.ruby-lang.org/en/3.4/Fiber.html ; https://docs.ruby-lang.org/en/3.4/Thread.html ; https://bugs.ruby-lang.org/issues/16786 ; https://bugs.ruby-lang.org/issues/20876 ; https://github.com/ruby/ruby/blob/master/include/ruby/thread.h ; NEWS files at https://github.com/ruby/ruby/tree/master/doc/NEWS and NEWS.md ; https://guides.rubyonrails.org/configuring.html
- Java: https://openjdk.org/jeps/444 ; https://openjdk.org/jeps/491 ; https://openjdk.org/jeps/506 ; https://docs.oracle.com/en/java/javase/25/core/structured-concurrency.html
- Python: https://peps.python.org/pep-0492/ ; pep-0567 ; pep-0684 ; pep-0703 ; pep-0734 ; pep-3156 ; https://docs.python.org/3/library/asyncio-eventloop.html ; https://www.gevent.org/api/gevent.monkey.html ; https://asgi.readthedocs.io/en/latest/specs/lifespan.html (title only)
- JavaScript: https://nodejs.org/api/async_context.html ; https://nodejs.org/api/cluster.html ; https://docs.libuv.org/en/v1.x/design.html ; https://bun.sh/docs/runtime/nodejs-compat ; https://bun.sh/docs/api/workers ; https://docs.deno.com/api/node/async_hooks/
- Go: https://go.dev/src/runtime/HACKING ; https://github.com/golang/go/blob/master/src/runtime/netpoll.go ; https://go.dev/doc/go1.14 ; https://pkg.go.dev/context
- Erlang: https://github.com/erlang/otp/blob/master/erts/doc/references/erl_nif.md
- .NET: https://learn.microsoft.com/en-us/dotnet/api/system.threading.executioncontext ; AsyncLocal page ; https://devblogs.microsoft.com/dotnet/configureawait-faq/
- Rust: https://github.com/rust-lang/rfcs/blob/master/text/2394-async_await.md ; https://rust-lang.github.io/async-book/ ; https://docs.rs/tokio (spawn_blocking, LocalKey) ; https://github.com/async-rs/async-std
- Kotlin: https://kotlinlang.org/docs/coroutine-context-and-dispatchers.html ; https://kotlinlang.org/docs/coroutines-basics.html ; kotlinx.coroutines API pages for Dispatchers.IO and ThreadContextElement
- Swift: https://github.com/swiftlang/swift-evolution/blob/main/proposals/0311-task-locals.md ; 0304-structured-concurrency.md
- Others: https://github.com/openresty/lua-nginx-module ; https://metacpan.org/pod/Coro and AnyEvent (via fastapi.metacpan.org source) ; https://crystal-lang.org/reference/latest/guides/concurrency.html ; https://crystal-lang.org/2025/01/09/1.15.0-released/ ; Crystal `fiber/execution_context.cr` ; https://ocaml.org/manual/5.3/effects.html ; parallelism.html ; https://github.com/ocaml-multicore/eio ; https://ziglang.org/download/0.16.0/release-notes.html (first 100k characters)
- PHP and servers: https://www.php.net/manual/en/language.fibers.php ; https://openswoole.com/docs/modules/swoole-runtime-flags ; https://www.php.net/manual/en/swoole-runtime.enable-coroutine.php ; https://frankenphp.dev/docs/worker/ ; Puma docs/architecture.md and README ; https://yhbt.net/unicorn/DESIGN.html ; https://gunicorn.org/design/ ; uWSGI Gevent and Options pages ; Passenger spawn_methods and config reference ; https://socketry.github.io/falcon/

Not reachable or not opened (claims marked [U]): Ruby `doc/fiber.md` (404); Rails IsolatedExecutionState API page (404); erlang.org documentation (certificate error; GitHub source used); Swoole project's own docs site; Deno runtime docs page (404); Puma deployment and fork_worker docs (404); Passenger architecture page (404). Facts left [U]: BEAM scheduling details, C# 5 and Kotlin 1.3 and OCaml 5.0 dates, Go file-IO and goroutine-local rationale, gevent/CPython history, Crystal preview_mt status, mod_php and php-fpm details.
