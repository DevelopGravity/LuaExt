# Performance

What the sandbox costs to run Lua, measured against stock Lua 5.5.1.

> **Scope: the interpreter only.** No PHP boundary, no value conversion, no callback
> bridge, no watchdog thread. That is deliberate — it is the only figure comparable to
> a Lua author's own benchmark, and the only one honestly quotable as "what LuaExt
> costs to run Lua". A recipe that crosses into PHP on every iteration is dominated by
> the boundary, not by anything on this page.

## In short

- **The limits cost the interpreter 0% to +5.5%** ([Results](#results)). The check is in
  the interpreter's own loops, so there is no setting to tune.
- **Sampling with the profiler is expensive on tight code** ([What the profiler
  costs](#what-the-profiler-costs)). Leave it off except while you are profiling.
- **Every crossing into PHP costs far more than a Lua instruction.** A script that
  writes one line per `io.write()` makes one output-callback call per line, and a
  streamed (`RangedFileSystem`) file makes one backend call per write. Fewer, larger
  writes are cheaper ([Output mode](#output-mode), [Filesystem backend
  shape](#filesystem-backend-shape)).
- **A sandbox costs a fixed amount to build**, so it is paid once per sandbox, not once
  per call ([Sandbox lifecycle](#sandbox-lifecycle)).
- **The `eval()` compile cache helps only a sandbox that evaluates the same source more
  than once** ([What the eval() compile cache saves](#what-the-eval-compile-cache-saves-and-when-it-saves-nothing)).

## Method

`tools/bench-vm.sh` compiles `third_party/lua-5.5.1/src/` **three times from the same
files, the same compiler and the same flags** (`-O2 -std=gnu11`), differing only in two
macros:

| Build | Macros | What it is |
|---|---|---|
| `stock` | `LUAEXT_LUA_HOOKS=0` | Upstream Lua 5.5.1, byte for byte — every patch is guarded by that macro |
| `shipped` | `LUAEXT_LUA_HOOKS=1` | What LuaExt ships: the interrupt check compiled into the four back edges a loop can close through, and into the entry of every Lua function call |
| `hooked` | `LUAEXT_LUA_HOOKS=0`, `LUAEXT_BENCH_HOOK=1` | A count-hook design: a `LUA_MASKCOUNT` hook (count 1000, the default of `luaext.hook_count`) whose body is **empty** |

Building the same tree three ways is the point. Timing a system `lua` binary instead
would measure that distribution's compiler flags at least as much as it measured us,
and would make any number here unquotable.

Timing is best-of-N — the minimum is the least noisy estimator available, since
scheduler interference and cache eviction can only ever make a run slower.

```bash
tools/bench-vm.sh 7        # best of 7; default is 5
```

It needs a C compiler (`cc`, or the one named by `CC`) and bash 4 or later. It prints
one line per benchmark with the three times in seconds, each build's ratio to `stock`,
a `total` line and the `shipped worst case` line. The table under
[Results](#results) is built from those lines: milliseconds are the seconds × 1000,
**Δ** is the ratio minus 1, **ns/iter** is the `shipped` time divided by the iteration
count (the counts are in `bench/vm-bench.c`), and **Run spread** compares the two
independent runs. The script prints the ratios, not Δ, ns/iter or the spread.

## Results

**Apple M2 Max, 12 cores, arm64** · Apple clang 21.0.0 · `-O2` · best-of-7, two
independent runs, values averaged. Measured 2026-10-28 against `22c2e1b`.

| Benchmark | Iterations | Stock | Shipped | Hooked | Shipped ns/iter | Shipped Δ | Hooked Δ | Run spread |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| arithmetic (while) | 20,000,000 | 82.5 ms | 87.1 ms | 227.6 ms | 4.35 | **+5.5%** | +175.7% | 1.5% |
| numeric for | 20,000,000 | 42.1 ms | 44.0 ms | 97.5 ms | 2.20 | **+4.5%** | +131.5% | 1.9% |
| generic for | 10,000,000 | 142.8 ms | 148.9 ms | 182.7 ms | 14.89 | +4.3% | +28.0% | 2.6% |
| tail recursion | 8,000,000 | 79.7 ms | 80.8 ms | 156.3 ms | 10.11 | +1.5% | +96.2% | 1.9% |
| recursion (non-tail) | 21,147,465 | 220.7 ms | 224.4 ms | 606.0 ms | 10.61 | +1.7% | +174.6% | 1.3% |
| function calls | 8,000,000 | 87.3 ms | 90.5 ms | 244.8 ms | 11.32 | +3.7% | +180.5% | 2.3% |
| table writes | 8,000,000 | 32.5 ms | 33.5 ms | 67.8 ms | 4.19 | +3.2% | +108.8% | 1.5% |
| string concat | 400,000 | 18.5 ms | 18.6 ms | 25.9 ms | 46.38 | +0.3% | +40.0% | 2.2% |
| pcall churn | 2,000,000 | 486.3 ms | 487.6 ms | 532.5 ms | 243.78 | +0.3% | +9.5% | 0.5% |
| **TOTAL** | **97,547,465** | **1192.4 ms** | **1215.4 ms** | **2141.1 ms** | | **+1.9%** | **+79.6%** | |

`recursion (non-tail)` is `fib(32)` three times over (21,147,465 calls) and is the worst
case for the call-entry check: nothing but calls, no loop, no tail call. It pays +1.7%,
about 0.2 ns per call.

## Reading it honestly

**Run-to-run spread is 0.5–2.6%, which is comparable to most of the per-benchmark
deltas.** Only the loop-only rows, at +4.3% to +5.5%, rise well above that noise floor. The
`arithmetic` row makes no calls, so the call-entry check cannot account for any of its
cost: the 2026-08-25 run at `4878718`, built without the call-entry check, gave +4.8%, and
the rise to +5.5% is 0.7 points, inside that row's own 1.5% run spread, so it is noise.
The honest quotable range is:

> **0% to +5.5% on the interpreter, +1.9% across the whole suite.**

That matches the mechanism. The check sits at four back edges — backward jumps,
numeric `for`, generic `for`, and tail calls — and at the entry of every Lua function
call, so its cost scales with **back edges and calls per unit of work**, not with wall
time. A `while i < N` loop is almost nothing but back edges, which is why it pays 5.5%
at 4.35 ns/iteration; `recursion (non-tail)`, which is almost nothing but calls, pays
1.7% at 10.61 ns per call. `pcall churn` spends 244 ns per
iteration inside call setup and error-handler machinery, so one extra, perfectly
predictable branch disappears into it.

## Why the third column exists

`hooked` is not a strawman: it is the count-hook design, and its hook body here
is **empty**. It still costs **+80% overall and +181% worst case**.

The expense was never the body. Any non-zero `hookmask` sets `ci->u.l.trap`, and a set
trap makes `vmfetch` call `luaG_traceexec` on *every instruction*. Raising
[`luaext.hook_count`](configuration.md#ini-settings) does not help, because the count throttles the hook body, not the
per-instruction call that reaches it.

So the interpreter patches (`lvm.c` and `ldo.c`) buy roughly a **40× reduction in enforcement overhead**
(+1.9% against +79.6% on the TOTAL row). It is also why `luaext.hook_count=0` does not void the limits:
the interpreter carries the check itself, so no INI setting can silently disarm it. The
count hook is armed only as a fallback, when the watchdog thread could not be started.
If `luaext.hook_count` is also 0, a CPU or wall-clock limit is refused with a
`ConfigurationError` instead of being accepted and left unenforced.

## What the profiler costs

`enableProfiler()` arms a `LUA_MASKCOUNT` hook, which makes it the same mechanism as the
`hooked` build above. The `hooked` ÷ `stock` ratios of the first table are therefore an
estimate of the price of sampling. The [Profiler](#profiler) table in the matrix
measures the real profiler.

| Workload shape | Cost with the profiler on (`hooked` ÷ `stock`) |
|---|---:|
| function calls | 2.80× |
| tight arithmetic loop | 2.76× |
| recursion (non-tail) | 2.75× |
| numeric `for` | 2.32× |
| table writes | 2.09× |
| tail recursion | 1.96× |
| string concat | 1.40× |
| generic `for` | 1.28× |
| `pcall` churn | 1.10× |
| **whole suite** | **1.80×** |

> **Sampling costs ~2.7× on dispatch-bound code, up to 2.8× worst case, and ~1.8×
> across a mixed workload.**

The spread is the whole point, and it is not proportional to how much work a script
does. The cost is per *instruction dispatched*, because a non-zero `hookmask` sets
`ci->u.l.trap` and a set trap routes `vmfetch` through `luaG_traceexec` on every
instruction. So a loop doing almost nothing per iteration pays most, and `pcall` churn —
244 ns of call machinery per iteration — barely notices at 1.10×.

Two consequences worth stating plainly. Lowering the sampling period does **not** reduce
this: the period throttles the hook *body*, not the per-instruction call that reaches
it, so a rarely-firing profiler costs nearly what a busy one does. And this is exactly
why sampling is opt-in rather than always-armed — paying 2.7× on every call to collect a
profile nobody reads is a trade the design does not make.

## The configuration matrix

Everything above answers one question: what the patched interpreter costs against stock
Lua. This section measures the configurations a host can choose — a compile cache, two
shapes of filesystem backend, three output modes, an opt-in profiler, the cost of a
sandbox before it runs anything.

`tools/bench-matrix.php` varies one axis at a time and prints the tables below, one
`##` block per table, after a header line with the architecture, the PHP version and the
repeat count. It is deliberately not a `.phpt` and does not run in CI, for the same
reason the memory figures below are not: a shared runner measures its neighbours as much
as it measures this extension.

```bash
make build && php -d extension=modules/luaext.so tools/bench-matrix.php 7   # best of 7; default is 7
```

It needs the extension built (`modules/luaext.so`) and PHP 8.5 or later. If the PHP you
run already loads another build of `luaext`, add `-n` so that only this one is loaded.

**Apple M2 Max, arm64** · PHP 8.5.10 NTS · best of 7 · measured 2026-09-05.

### eval() compile cache

| Chunk | Cache off | Cache on | |
|---|---:|---:|---:|
| `return 1` (8 B) | 5.3 µs | 4.1 µs | 1.29× |
| small loop (42 B) | 6.6 µs | 4.4 µs | 1.51× |
| compute (~250 B) | 34.9 µs | 29.9 µs | 1.16× |
| 60 functions (3.5 KB) | 51.4 µs | 12.9 µs | **3.99×** |

**The gain tracks how much of the call is parsing.** A chunk that does real work amortises
its own parse — `compute` is 1.16× because most of its 30 µs is execution the cache cannot
touch. A large chunk that returns quickly is almost entirely parse, and gains most.

### Profiler

| Workload | Off | On | |
|---|---:|---:|---:|
| tight `while` loop | 28.8 µs | 66.6 µs | **2.31×** |
| function calls | 27.9 µs | 64.2 µs | **2.30×** |
| mixed compute | 27.5 µs | 36.9 µs | 1.34× |

The mechanism is the one behind the `hooked` column above: the cost is per instruction
*dispatched*, so dispatch-bound code pays most. The workloads differ from the first
table's, so the ratios differ too. The script samples every 0.002 s (`enableProfiler(0.002)`).

### Output mode

500 `io.write` calls per iteration.

| Mode | Per call | |
|---|---:|---:|
| `Buffer` | 56.7 µs | 1.00× |
| `Discard` | 50.8 µs | 0.90× |
| `Callback` | 159.1 µs | **2.81×** |

**`Callback` costs roughly 3×**, and that is the boundary rather than the sink: every chunk
crosses into PHP and back. Here every `io.write()` ends in a newline, and a newline is a
flush point, so each write is one chunk and one crossing. A script that writes the same
bytes with fewer newlines is delivered in chunks of up to `outputChunkBytes` instead (see
[the flush points](cookbook.md#capturing-or-streaming-output)).

`Callback` buys streaming: output leaves the sandbox as it is produced instead of
sitting in its buffer, where it is charged against `Limits::$memoryBytes`. The budget
`Limits::$outputBytes` still counts everything the script emits, delivered or not (the
benchmark sets it to 0, unlimited). So the trade is latency and memory against throughput.
`Discard` is the floor, and the gap between it and `Buffer` is what retaining the bytes
costs.

### Filesystem backend shape

40 writes plus a full read-back per iteration.

| Backend | Per call | |
|---|---:|---:|
| `FileSystem` (buffered) | 26.7 µs | 1.00× |
| `RangedFileSystem` (streamed) | 626.0 µs | **23.40×** |

**This is the largest single choice in the matrix, and the direction surprises people.**
A buffered `FileSystem` is read whole at open and written whole at close: 40 writes cost
*one* backend `write()` call. A `RangedFileSystem` streams, so each write is its own
`writeRange()` — 40 boundary crossings instead of one.

So `RangedFileSystem` is not the faster interface; it is the **scalable** one. It exists
so a script can work with a file too large to hold whole in the sandbox — a buffered
handle holds the entire file, charged against `VfsQuota::$maxTotalBytes` and
`Limits::$memoryBytes` — and so a write reaches the backend when it happens rather than
at close. If your files are small and your scripts write in many small pieces, the
buffered backend is both simpler and far quicker. Implement `RangedFileSystem` when the
file size demands it, not by default. [docs/cookbook.md](cookbook.md#implementing-a-filesystem-backend)
shows both shapes.

### Sandbox lifecycle

| Step | Cost |
|---|---:|
| construct + close (no script) | 32.9 µs |
| construct + close (vfs granted) | 36.0 µs |
| construct + eval + close | 82.9 µs |

The last row evaluates the "compute" chunk of the cache table once.

**A per-request sandbox pays ~33 µs before it runs anything.** That is a fresh
`lua_State`, its standard library and the capability filtering, measured with the default
configuration. Granting the VFS adds ~3 µs. This is the figure that decides whether the
compile cache can help you at all: a sandbox built, evaluated once and closed never sees
a warm cache.

## What the eval() compile cache saves, and when it saves nothing

`eval()` parses its source on every call and discards the chunk.
`SandboxConfig(cacheCompiledChunks: true)` keeps it instead, bounded by
`Limits::$maxCachedChunks` (default 64).

The measured figures are in [the matrix above](#eval-compile-cache); this section is the
part a table cannot say.

> **~4× on a chunk of real size — but only for a sandbox that outlives several
> evaluations of the same source.**

The ratio is a property of the chunk, not of the cache, which is why the matrix names
its workloads.

**The second half of that sentence matters as much as the first.** A sandbox built per
request, evaluated once, and closed compiles into an empty cache every time and gains
**nothing**. Measured on this machine, that shape pays ~84 µs before the script body even
runs: ~33 µs to construct the interpreter (the lifecycle table above) and ~51 µs to parse
a 3.5 KB chunk (the uncached column of the cache table). The cache cannot touch either.
If that is your pattern, this setting is pure overhead and should stay off.

It is also why the gain is single-digit rather than the ~10× that comparing `eval()`
against `compile()` + `call()` suggests: the cache key is the chunk name and the source, so every
call still copies and hashes the whole source to look it up. That cost scales with the
script, and it is the price of a lookup that cannot collide.

The cached chunks are ordinary Lua objects allocated through the sandbox's own allocator,
so they count against `memoryBytes` and appear in `stats()->cachedChunks`. That is the
reason the feature is off by default: switching it on moves a sandbox closer to its own
ceiling, which is not a thing to do to a caller who never asked for it.

## Memory across many sandboxes

A long-lived worker creates and closes sandboxes indefinitely, so "does a create/close
cycle leave anything behind" is a different question from anything above.

**Apple M2 Max, arm64** · PHP 8.5.9 NTS · macOS 26.6.2 · measured 2026-08-27 against
`91a9c2f`, with `leaks --atExit` under `MallocStackLogging=1`. Each cycle constructs a
sandbox, evaluates a small table-building script, and closes it.

```
1,600 cycles   →   0 leaks for 0 total leaked bytes
10,000 cycles  →   RSS +560 KiB, PHP heap flat at 2,048 KiB throughout
```

Nothing is unreachable, and the RSS figure is allocator arena growth rather than
accumulation. The per-1,000-cycle deltas say so directly:

```
+0, +144, +16, +16, +0, +32, +0, +32, +288, +32 KiB
```

Three rounds grew by nothing at all, and a genuine per-cycle leak cannot skip rounds: even
a 1-byte-per-cycle leak would add ~1 KiB to every round, and a leak of the observed
average (0.056 KiB/cycle) would show every round growing ~56 KiB instead of three flat
ones. For reference, a PHP process with no extension loaded grows ~176 KiB on its own over
a comparable loop.

> **A create/close cycle leaks nothing.** Worker-mode use does not accumulate, provided each sandbox is closed; see [Closing a sandbox](cookbook.md#closing-a-sandbox).

This is deliberately not a `.phpt`. An RSS assertion on a shared CI runner measures the
runner's allocator and its neighbours as much as it measures this extension.

## Caveats

- **arm64 and clang only.** The interpreter benchmark was run with Apple clang on arm64.
  The extension also builds with GCC on x86-64, but nothing here was measured there, and
  the dispatch differs between compilers: `LUA_USE_JUMPTABLE` selects computed goto when
  `__GNUC__` is defined (GCC and clang) and a `switch` otherwise. Re-run this on a target
  before quoting these numbers for it.
- **Release flags.** `-O2`, matching a release build. A `-O0` comparison would flatter
  the patched build by drowning it in dispatch cost.
- **Not a throughput benchmark for the extension.** Calls into registered PHP callables
  and methods, value conversion in either direction, object proxies, `require()` and
  the module resolver are different measurements that this file does not make. Two
  properties of that path are worth knowing:
  - With `Limits::$billHostTime` off (the default), both timing clocks are paused across
    every host crossing, and `stats()` reports the time spent there
    (`phpWallClockSeconds`, `phpCpuSeconds`, `vfsWallClockSeconds`, `vfsCpuSeconds`)
    either way. Billing is a limits question, not a speed one.
  - Each time a host callback returns with no other host frame open, the PHP objects the
    script no longer holds are released, destructors included, and its waiting `__gc`
    finalisers run. The work grows with what was dropped, and a destructor's own time
    is not billed to the script while `billHostTime` is off. See
    [docs/lua-api.md](lua-api.md#object-proxies) and [docs/exceptions.md](exceptions.md#exceptions-from-destructors).
  Sandbox construction, the output modes, the filesystem backends and profiling *are*
  covered, in the sections above.
- **The memory figures are macOS-only.** `leaks` has no Linux equivalent used here; the
  valgrind CI leg covers that platform on a much shorter run, and the plateau shape
  above has not been reproduced under a different allocator.
