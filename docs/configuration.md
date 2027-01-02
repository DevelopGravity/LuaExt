# Configuration

Everything a host chooses, in one place: `SandboxConfig`, `Capabilities`, `Limits`,
`VfsQuota`, output, the INI settings, and the usage figures a sandbox reports. Names,
defaults and types match `stubs/luaext.stub.php`, and `tools/check-docs-api.php` fails the
build if the tables drift.

`SandboxConfig` is the single argument to `new Sandbox()`. Every field has a default, so
`new Sandbox()` is a complete, untrusted, fully bounded interpreter.

All four value objects (`SandboxConfig`, `Capabilities`, `Limits`, `VfsQuota`) are
immutable. `with(name: value, …)` returns a copy with the named fields replaced. It takes
named arguments only, and an unknown name throws `ConfigurationError`. Calling
`__construct()` a second time on an existing object throws `ConfigurationError` too.

- [SandboxConfig](#sandboxconfig)
- [Capabilities](#capabilities)
- [Limits](#limits)
- [Where the timing limits are actually checked](#where-the-timing-limits-are-actually-checked)
- [VfsQuota](#vfsquota)
- [Output](#output)
- [INI settings](#ini-settings)
- [Usage statistics](#usage-statistics)

## SandboxConfig

| Field | Default | Meaning |
|---|---|---|
| `capabilities` | `null` | A `Capabilities`. `null` is the untrusted baseline. |
| `limits` | `null` | A `Limits`. `null` is the default `Limits`. |
| `filesystem` | `null` | A `FileSystem` backing the `io`/`os` file API. Required when `vfs` or `vfsWrite` is on. |
| `vfsQuota` | `null` | A `VfsQuota`. `null` is the default `VfsQuota`. |
| `moduleResolver` | `null` | A `ModuleResolver`, asked by `require()` last. |
| `modulePaths` | `['/?.lua', '/?/init.lua']` | `require()` search patterns for the VFS; `?` is replaced by the module name. |
| `outputMode` | `OutputMode::Buffer` | Where `print()` and `io.write()` output goes. See [Output](#output). |
| `outputCallback` | `null` | A `Closure` receiving `(string $chunk, bool $isStderr)`. Required by `OutputMode::Callback`, refused with any other mode. |
| `outputChunkBytes` | `8192` | Bytes buffered before the output callback is invoked. `0` hands every write straight to the callback; a negative value throws `ConfigurationError`. |
| `seed` | `null` | Lua's string-hash seed. `null` draws from the system CSPRNG. A fixed integer needs `deterministic: true`, because it forfeits hash-flooding protection. |
| `deterministic` | `false` | Makes a run reproducible: authorises a fixed `seed`, pins `os.time()` and `os.date()`'s default time to epoch zero, and makes `os.clock()` report `0.0`. Use `!`-prefixed `os.date()` formats when the output must also be independent of the host's timezone. The order `pairs` walks keys that are tables or functions in is not reproducible: it depends on a secret of the process. |
| `cacheCompiledChunks` | `false` | Keeps the chunks `eval()` compiles, so repeating the same source skips the parser. Bounded by `Limits::$maxCachedChunks`. Only a sandbox that outlives several `eval()` calls of the same source gains from it. Off by default because a cached chunk is charged against `memoryBytes`. |
| `sealMode` | `SealMode::Checksum` | How `dump()` seals bytecode and what `compileBinary()` accepts. `Checksum` is an unkeyed xxh128, which detects corruption but does not authenticate. `Authenticated` is an HMAC-SHA256 keyed by `bytecodeKey`. |
| `bytecodeKey` | `null` | The HMAC key, at least 16 bytes. Required by `SealMode::Authenticated` and refused with `Checksum`. Generate one per process with `random_bytes(32)` and keep it out of the store the bytecode lives in. |
| `classes` | `[]` | Class names registered at construction, as `registerClass()` with no overrides would. Entries must be non-empty strings; the classes need only be loaded when the `Sandbox` is built. |

A combination that cannot be satisfied throws `ConfigurationError` when the config is
built, or when `with()` derives it, and never produces an object:

- `vfs` or `vfsWrite` without a `filesystem`. `Capabilities::trusted()` turns `vfs` on, so
  a trusted sandbox must supply one.
- `vfsWrite` without `vfs`.
- `debugHooks` together with a CPU or wall-clock limit (see [Capabilities](#capabilities)).
- A fixed `seed` without `deterministic: true`.
- `SealMode::Authenticated` without a `bytecodeKey`, a `bytecodeKey` with `SealMode::Checksum`, or a key shorter than 16 bytes.
- `outputMode: OutputMode::Callback` without an `outputCallback`, or an `outputCallback` with any other mode.
- A negative value in `Limits` or `VfsQuota`, and a NaN or negative `cpuSeconds` or `wallClockSeconds`.
  `new Limits(...)` accepts them; the error comes when the object is used in a
  `SandboxConfig` or passed to `setLimits()`.

For sealed bytecode, see [SECURITY.md](../SECURITY.md).

## Capabilities

Trust is a single object, `Capabilities`, passed inside `SandboxConfig`. The default
constructor (`new Capabilities()`) *is* the untrusted baseline — there is no separate "safe
mode" flag to forget. `Capabilities::untrusted()` is the same object.
`Capabilities::trusted()` is a preset that flips some flags. Individual flags can always be
overridden with `with()` regardless of preset.

| Capability | Untrusted default | `trusted()` | Notes |
|---|---|---|---|
| `loadBytecode` | `false` | `false` | Lets the host call `compileBinary()`, and scripts and resolvers load precompiled bytecode. Stays off even when trusted — see [SECURITY.md](../SECURITY.md). Must be opted into explicitly with `with()`. Unsealed blobs, and a script's own `load()` of a binary chunk, additionally need the operator to set [`luaext.allow_raw_bytecode`](#ini-settings). |
| `compileAtRuntime` (Lua-visible `load()`) | `false` | `true` | |
| `dumpBytecode` | `false` | `true` | Exposes `string.dump()` and `LuaFunction::dump()`. |
| `require` | `false` | `true` | Also gates `Sandbox::preloadModule()`. Resolution order is `package.loaded` → cycle guard → limits → `package.preload` → the VFS along `modulePaths` → `ModuleResolver`. |
| `vfs` / `vfsWrite` | `false` / `false` | `true` / `false` | Exposes the `io`/`os` file API. Write access is a separate flag even when trusted. A `SandboxConfig` with either flag needs a `FileSystem`, and one with `vfsWrite` but not `vfs` is refused: `vfsWrite` widens read access rather than replacing it. |
| `coroutines` | `true` | `true` | On by default in both presets, capped by `maxLiveCoroutines`/`maxCoroutineDepth`, and strictly call-scoped. |
| `osTime` | `true` | `true` | Exposes `os.time()`, `os.date()` and `os.difftime()`. |
| `osEnv` | `false` | `false` | Exposes `os.getenv()`, restricted to `osEnvAllowList`. |
| `osEnvAllowList` | `[]` | `[]` | Environment variable names `os.getenv()` may read when `osEnv` is on. Each entry must be a non-empty string without NUL or `=`, or `ConfigurationError` is thrown. |
| `debugTraceback` | `true` | `true` | |
| `debugIntrospect` | `false` | `true` | `debug.getinfo()`, `debug.getlocal()`, `debug.getupvalue()`. |
| `debugMutate` | `false` | `false` | The mutating half of the debug library. Never flipped by a preset. |
| `debugHooks` | `false` | `false` | Exposes `debug.sethook()`, which displaces the interpreter hook that delivers a timing limit when the watchdog thread cannot start. Enabling it while a CPU **or** wall-clock limit is set throws `ConfigurationError`, at construction and in `setLimits()`; set both to `null` to use it. Never flipped by a preset. |
| `utf8` | `true` | `true` | |
| `gcControl` | `false` | `true` | The `collectgarbage()` tuning verbs, not just the read-only ones. |
| `warn` | `false` | `true` | Exposes `warn()`; output goes to the sandbox's sink, never to stderr. |

> **Every flag in this table gates real behaviour and is covered by tests.** To check what this build implements, ask the feature map:
>
> ```php
> Sandbox::features()['capabilities']['vfs']; // true in this build
> ```
>
> It covers every boolean capability and reports whether *this build implements it*, which is a different question from whether a `Capabilities` object will accept it. `vfs` and `vfsWrite` are refused at construction without a `FileSystem` — that is a rule about configuration, not a statement about what is built. `features()` also reports `cpuLimit` and `wallClockLimit` (each a `LimitSupport`), `cpuResolutionSeconds`, `threadSafe` and `platform`; see [platform-support.md](platform-support.md).

A script that touches a capability it was not granted gets `FeatureNotGrantedError`, naming the capability.

## Limits

`Limits` caps resource use independent of trust level. Defaults:

| Limit | Default |
|---|---|
| `memoryBytes` | 32 MiB |
| `cpuSeconds` | 1.0 |
| `wallClockSeconds` | 5.0 |
| `outputBytes` (+ `outputOverflow`) | 1 MiB, overflow `Fail` |
| `maxLiveCoroutines` | 64 |
| `maxCoroutineDepth` | 16 |
| `maxCallDepth` | 200 |
| `maxModules` | 64 |
| `maxRequireDepth` | 16 |
| `maxStringLength` | 64 MiB |
| `maxSourceBytes` | 1 MiB |
| `maxConversionDepth` | 64 |
| `maxCachedChunks` | 64 |
| `billHostTime` | `false` |

**Zero lifts a limit.** `memoryBytes`, `cpuSeconds` and `wallClockSeconds` are nullable, and
`null` and `0` both mean no limit. Every other limit is a plain `int`, where `0` means no
limit and `null` is not accepted. The one exception is `maxConversionDepth`, below.

**Time and output budgets are spent over the sandbox's life, not per call.** `cpuSeconds`,
`wallClockSeconds` and `outputBytes` are totals across every call the sandbox makes. A
sandbox that has used its CPU budget refuses the next call, so a long-lived sandbox needs a
budget sized for its whole life. Time between calls is not counted. `setLimits()` does not
reset what has been consumed: the new budget is the new limit minus what is already spent.
Output has one exception: in `OutputMode::Buffer`, `takeOutput()` hands the drained bytes'
share of `outputBytes` back. In the other two modes nothing refills it.

| Limit | Unit and meaning | At the limit |
|---|---|---|
| `memoryBytes` | Bytes of the Lua heap plus the host-side buffers charged to the sandbox (see [Memory accounting](#memory-accounting)). | `MemoryLimitError`, fatal. |
| `cpuSeconds` | Seconds of CPU on the thread running the script, summed over the sandbox's life. | `CpuLimitError`, fatal. |
| `wallClockSeconds` | Seconds of wall time spent inside calls, summed over the sandbox's life. Time in host callbacks counts only with `billHostTime`. | `WallClockLimitError`, fatal. |
| `outputBytes` | Bytes of `print()` and `io.write()` output the sandbox may emit; in `OutputMode::Buffer`, `takeOutput()` refills it. | `outputOverflow` decides. `Fail`: `OutputLimitError`, fatal, so a script cannot `pcall` past its own budget. `Truncate`: the excess is dropped and `stats()->outputTruncated` is set. |
| `maxLiveCoroutines` | Coroutines alive at once. A full collection runs before a request is refused, so finished coroutines left lying around do not count. | `CoroutineLimitError`, fatal. |
| `maxCoroutineDepth` | Nested `coroutine.resume()` depth. | `CoroutineLimitError`, fatal. |
| `maxCallDepth` | Host callbacks nested inside each other: Lua calls PHP, which calls back into Lua, and so on. | `HostAbortError`, fatal. |
| `maxModules` | Modules `require()` may load in the sandbox's life, preloaded ones included. | `HostAbortError`, fatal. |
| `maxRequireDepth` | Nested `require()` depth. | `HostAbortError`, fatal. |
| `maxStringLength` | Bytes in the longest single Lua string, checked at the interpreter's string allocator whichever operation builds it. Strings of up to 40 bytes are always allowed, so 40 is the effective floor. | A catchable Lua error. |
| `maxSourceBytes` | Bytes of a chunk handed to `eval()`, `compile()`, `compileBinary()`, `validate()`, a module resolver or a script's `load()`. | `SourceLimitError`, fatal, from `eval()`, `compile()` and `compileBinary()`. `validate()` reports `valid: false` with a `null` line. A script's own `load()` returns `nil, message`. In `require()` it is a catchable `ModuleNotFoundError`. |
| `maxConversionDepth` | Nesting depth when converting a value between PHP and Lua, in either direction. **`0` does not lift it: it means the default, 64.** Values above 512 are held at 512. A conversion also stops when too little [C stack](platform-support.md#c-stack) is left: a running script gets the catchable `C stack overflow` error, and the host a `ConversionError` or `RuntimeError`. | `ConversionError`, fatal. |
| `maxCachedChunks` | Distinct chunks `eval()` keeps when `cacheCompiledChunks` is on. Bounds retention only. | `eval()` keeps working and stops caching. |
| `billHostTime` | Whether time in host code counts against the two time limits. See [below](#where-the-timing-limits-are-actually-checked). | — |

A **fatal** error cannot be caught by the script's `pcall()`; it ends the call and reaches
the host as an exception. See [exceptions.md](exceptions.md).

`$sandbox->limits()` returns the limits in force, and `$sandbox->setLimits($limits)`
replaces all of them at once, taking effect at once, including for a call already running.
A ceiling set below current usage unwinds nothing; the next allocation, deadline check or
write that would exceed it is refused. To change one field:

```php
$sandbox->setLimits($sandbox->limits()->with(cpuSeconds: 2.0));
```

`setLimits()` throws `ConfigurationError` if a deadline cannot be armed (for example a
platform with no per-thread CPU clock), or if the limits would be combined with `debugHooks`.

### Memory accounting

`memoryBytes` also covers PHP-side allocations made on a script's behalf:

- The copy made while a result is converted for the host, released when conversion ends.
- The host exceptions a script retains in error values. The message of every kept error is
  charged, capped at 8 KiB. The object of a catchable `RuntimeError` is kept only while the
  total stays within seven eighths of `memoryBytes`; beyond that the error carries a
  shortened message and no object, whether or not the script ever caught it. The object is
  also not kept when PHP's `memory_limit` leaves less than about 4 MiB of room beyond its
  cost, whatever `memoryBytes` says.
- A fatal host exception is not kept on any error value a script can hold. The one object
  the call needs for delivery is held outside the script's reach until the outermost call
  returns. If an `exit()` is pending at that return, it is held until the next outermost
  call, `close()` or the end of the request.

PHP's own `memory_limit` bounds the host-side memory a script can cause (output and file
buffers, the arguments of a call into the host, a converted result) whatever `memoryBytes`
says, because `memoryBytes` may be set above what PHP has left. Such a request is refused
with `MemoryLimitError`, and the error names the limit that refused. The check keeps a
margin of about 2 MiB: when PHP is within that of its limit, calls that need any memory of
their own (any host call, with or without arguments, a first `print()`, an `io.open()`) are
refused too, so a host that sizes `memory_limit` close to its own working set should leave
that much room above it.

By default the Lua heap itself comes from `malloc`, so it does not appear in
`memory_get_usage()` and is bounded only by `memoryBytes`. With
[`luaext.use_zend_mm`](#ini-settings) on, it is allocated from PHP's allocator, is visible
there and answers to `memory_limit` as well.

#### Finalisers (`__gc`) and host callbacks

A script's finalisers wait while a host callback is running, and run when it returns, in
the window where no other host frame is open. There the sandbox also collects in full first
when its own budget or PHP's `memory_limit` is nearly spent, so a script that calls a host
function in a loop, or hands a host loop a Lua function that returns before the next call,
does not reach `MemoryLimitError` for memory it no longer holds.

- **When the window is skipped.** The finalisers wait for the next window while a callback
  that called back into Lua, a `FileSystem` call or the module resolver is still open. A
  collector the script stopped is not restarted.
- **A long callback.** A host callback that itself calls a Lua function many times
  (`array_map` or `usort` with a Lua comparator, an event pump) stays open for the whole
  loop, and no window comes. Inside it, the extension's own finalisers that touch no script
  value (the error values a script caught, the callables and the proxies it dropped) run as
  the collector reaches them. The PHP objects behind them are released, `__destruct`
  included, each time a Lua function the callback called returns to it. What waits is billed
  against `memoryBytes` until it is released, so it never grows memory the budget does not
  see.
- **Order.** The script's own `__gc` functions still wait until the callback returns, and
  so do the values queued behind one of them in the same collection cycle, because Lua calls
  finalisers newest-marked first and the extension keeps that order. A later cycle starts
  afresh. See [lua-api.md](lua-api.md#inside-one-long-callback).
- **What remains.** Each of the script's own finalisers waits, with its memory, and so do
  the host values queued behind it in its own cycle. A script that makes enough tables with
  a `__gc` inside one long callback, or drops host values in the same cycle as such a table,
  can still reach `MemoryLimitError` although it keeps little. A larger `memoryBytes`, or
  splitting the work over several calls, avoids it.
- **At the next entry.** Waiting finalisers run first at the next `eval()`, `call()`,
  `compile()`, `validate()`, `compileBinary()`, `LuaFunction` call or `dump()`, or any other
  method that allocates in the interpreter (`getGlobal()`, `setGlobal()`, `wrapCallable()`,
  the `register…()` methods, `unregister()`, `preloadModule()`), when the ledger stands near
  its limit and finalisers are waiting. The host objects they queued are released then.
  - A destructor there can throw, close the sandbox or call `exit()`, and the call that
    follows is then not run.
  - A destructor that suspends its Fiber leaves the objects still to be released in that
    Fiber until it is resumed or destroyed. They stay billed against `memoryBytes` and are
    not seen by a call another Fiber makes meanwhile.
  - The run is inside that call's limits: a `__gc` that loops is stopped by them, and the
    call ends with the limit error. The budget is raised by 64 KiB for that run alone.
  - A `__gc` that keeps what it makes cannot raise the budget for anything later: the ledger
    never stands above the limit by more than the 64 KiB, and a script that does this to
    itself can need one call for each finaliser that waits. A collector the script stopped is
    not restarted, so the sandbox it filled stays full. See
    [Closing a sandbox](cookbook.md#closing-a-sandbox).

## Where the timing limits are actually checked

`cpuSeconds` and `wallClockSeconds` are enforced by a watchdog thread that does one thing
when a deadline passes: it sets a flag. Something has to *read* that flag, and the reads
all live in code this extension controls — the interpreter loop's backward jumps and tail
calls, the patched loops inside the string and `utf8` libraries, and the boundary a host
callback returns through.

**Nothing reads it inside PHP, and that is a design decision rather than a gap.** A
registered callable is the host's own trusted code, invited across the boundary by the
host — the opposite of the untrusted Lua the sandbox exists to contain. Killing it
mid-statement would mean interrupting a transaction half-committed, a lock held, a file
handle open, in code that never agreed to being stopped. So a callable that blocks —
`sleep()`, a slow query, an HTTP request without a timeout — always runs to completion,
and the deadline is acted on at the first moment the sandbox is back in charge.

PHP's own `max_execution_time` machinery *can* interrupt a blocking call, but it is not
used: it delivers a `zend_bailout` that ends the entire request rather than the
script, cannot be scoped to one sandbox, and would fight the host over a setting the host
owns. Every part of that is worse than letting trusted code finish.

**Whether host time is billed at all is `Limits::$billHostTime`, and it defaults to
off.** By default every crossing — a registered callable, the output callback, a
`ModuleResolver` — pauses both clocks for exactly its own duration: host code is the
host's own, and its time is not the script's doing. `stats()` then reports only the time
the script itself spent, and a slow callback cannot trip a limit the script never
threatened. The host time is not invisible, though: `stats()` reports it separately in
`phpWallClockSeconds`/`phpCpuSeconds` (and filesystem backends in
`vfsWallClockSeconds`/`vfsCpuSeconds`), accumulated whether or not it was billed — so a
slow callback shows up in the numbers without becoming the script's problem. The
nesting rules are `pauseTimers()`'s: Lua re-entered from a callback is always billed,
and a callback that calls `resumeTimers()` opts its own frame back in. A `pauseTimers()`
made inside a `FileSystem` backend, a `ModuleResolver` or an output callback ends when that
service returns.

With `billHostTime: true`, host time is the script's time. Measured, with
`wallClockSeconds: 0.5` and a callback that sleeps two seconds:

```
outcome:        WallClockLimitError
actual elapsed: 2.00s        <- ran 4x its limit
stats wall:     2.004s       <- the callback's time was counted
```

The limit is honoured but late: the breach is delivered the instant the callback returns,
the script cannot run another instruction, and the overshoot is bounded by a single
callback's duration — the check at the return boundary means a breach can never span a
chain of them. `pauseTimers()` is then the per-call opt-out.

Either way, **bounding a callback's own duration is the host's job** — put timeouts on
your own I/O, since only the host knows what its code can safely be interrupted by. With
billing off that is the whole story: a blocked callback outlasts every timing limit, the
same trade `VfsQuota::$billWallTime` makes for filesystem backends.

How far past a deadline a script can run depends on the platform's clock; see
[platform-support.md](platform-support.md), and the INI settings
[`luaext.watchdog_resolution_us`](#ini-settings) and [`luaext.hook_count`](#ini-settings).

## VfsQuota

Filesystem access has its own budget, independent of `Limits` and applied before a backend
is ever called. Every field is enforced — see
[tests/06-vfs/quotas-bound-what-a-script-can-demand.phpt](../tests/06-vfs/quotas-bound-what-a-script-can-demand.phpt),
which drives each one at the bound it names. Every field is a plain `int` where `0` lifts
the bound.

| Field | Default | Bounds |
|---|---:|---|
| `maxOpenHandles` | 16 | file handles open at once |
| `maxFileBytes` | 1 MiB | the size of any one file |
| `maxTotalBytes` | 8 MiB | bytes buffered across all handles, charged against the memory limit |
| `maxFiles` | 128 | files that may exist in the namespace (a removed file frees its slot, as does the target a rename replaces; handles open on either path stop writing back) |
| `maxOperations` | 10000 | charged calls into the backend **per sandbox call** (see below for what is not charged) |
| `maxPathLength` | 255 | the canonical path, in bytes |
| `maxPathDepth` | 16 | path components |
| `billWallTime` | `false` | whether time inside a backend call counts against the wall clock; CPU time is charged either way |

Two of these behave differently from the rest and are worth stating plainly.

**`maxOperations` refills.** It is spent per sandbox *call* and reset for the next one, so
a host that runs many calls does not find the hundredth refused because the first
ninety-nine spent the budget. A nested call reached through a host callback is part of the
call already running and does not get a fresh budget — otherwise a script could reset its
own quota by bouncing through the host.

**`maxOperations` is a floor, not an exact count of backend calls.** `os.remove` makes one extra
existence (stat) call and `os.rename` up to three, and these are not charged. The file-count recount
run when the namespace sits at `maxFiles` is billed after its walk, so one walk can overshoot the
cap before the next operation is refused. `stats()->vfsOperations` counts every crossing.

**`billWallTime` defaults to off**, which means a backend that hangs will not trip
`WallClockLimitError` on its own. That is the same trade the timing limits make for every
host callback (see [Where the timing limits are actually checked](#where-the-timing-limits-are-actually-checked)):
the host, not the script, is doing that work, and trusted code is allowed to finish. See
[SECURITY.md](../SECURITY.md) on what that costs.

The split between fatal and catchable follows what a refusal costs the host: reaching a
*resource* bound (handles, bytes, files, operations) is fatal, because a script able to
catch it would retry and the host would pay again. Refusing a *request* before any work
happens (an overlong path, too deep a path, a range past `maxFileBytes`) is catchable,
because the script can legitimately adapt and the refusal cost nothing.

## Output

`outputMode` chooses where a script's `print()` and `io.write()` output goes:

| `OutputMode` | Behaviour |
|---|---|
| `Buffer` (default) | Output accumulates in the sandbox. `getOutput()` reads it and leaves it; `takeOutput()` reads and clears it, and hands the drained bytes' share of `Limits::$outputBytes` back. |
| `Callback` | Output streams to `outputCallback(string $chunk, bool $isStderr)` in chunks of at most `outputChunkBytes`. Standard error (`io.stderr`) goes in its own chunks with `$isStderr` true. `close()` delivers what is still owed; a callback that throws during that delivery ends it, the exception reaches the caller of `close()`, and what was owed is dropped. |
| `Discard` | Output is dropped silently. It still counts against `outputBytes`. |

`Limits::$outputBytes` and `Limits::$outputOverflow` bound the output in every mode; see
[Limits](#limits). `stats()->outputBytes` counts bytes emitted over the sandbox's life and
is never rewound by `takeOutput()`. `stats()->outputTruncated` becomes true when any output
was lost (a write refused for the output or memory budget in either `OverflowBehavior`, or
bytes dropped because the callback failed) and stays true after `takeOutput()`, so a host
that drained a truncated buffer still knows it was incomplete.

`getOutput()` throws `MemoryLimitError` if PHP's `memory_limit` cannot take a copy of the
buffer; `takeOutput()` hands the buffer over without a copy.

## INI settings

All four settings are `PHP_INI_SYSTEM`: set them in `php.ini`, a `conf.d` file, a `-d`
option or the server configuration. `ini_set()` cannot change them and returns `false`. A
value out of range is rejected and the setting keeps its default. A value that is not a
number is read as `0`, with a PHP warning.
Each is read when a sandbox is built or a limit is armed; `luaext.use_zend_mm` is captured
per sandbox at construction, so changing it never mixes allocators inside one sandbox.

| Setting | Default | Accepts | Effect |
|---|---|---|---|
| `luaext.hook_count` | `1000` | an integer from `0` to 2147483647 | Instruction interval of the fallback interrupt hook. |
| `luaext.watchdog_resolution_us` | `500` | an integer from `0` to 1000000 (microseconds) | Floor on the watchdog thread's wake-ups. |
| `luaext.allow_raw_bytecode` | `0` | `0` or `1` | Whether unsealed binary chunks may be loaded. |
| `luaext.use_zend_mm` | `0` | `0` or `1` | Whether the Lua heap is allocated from PHP's allocator. |

**`luaext.hook_count`.** The count hook exists only as a fallback: it is armed when the
watchdog thread could not start (or could not restart in a forked child), and then it is
what turns a deadline into a stopped script. A lower value notices a limit sooner; a
higher one costs less per instruction. With a working watchdog it has no effect on whether
a limit is enforced. `0` disables the hook. On a build whose watchdog thread cannot start,
that means nothing can deliver a CPU or wall-clock limit: `setLimits()` or construction
refuses the limit with `ConfigurationError`, and a forked child that lost its watchdog
stops the call with `HostAbortError`. Leave it at the default unless you have measured a
reason to change it. See [performance.md](performance.md).

**`luaext.watchdog_resolution_us`.** The watchdog never sleeps for less than this. It
bounds how far past its budget a script can run, and how much a mostly idle process pays
for the thread. `0` selects the default, 500 µs, although `ini_get()` still reports `0`.
Values above 1000000 are refused. Lower it only when limits of a few milliseconds must be
tight.

**`luaext.allow_raw_bytecode`.** Off by default, and that is the security posture rather
than a preference: Lua's loader checks a chunk's header and little else, so a corrupted
instruction stream can reach the interpreter. It governs *unsealed* blobs on all three ways
in: `compileBinary()`, a `ModuleResolver` returning a binary module, and a script's own
`load($bytes, $name, "b")`. A sealed blob given to `compileBinary()` or returned by a resolver is verified and always
allowed. A script's own `load()` of a binary chunk needs both the `loadBytecode`
capability and this setting, and a seal is never consulted there. Turn it on only for a process that
loads bytecode it produced and stored itself. See [SECURITY.md](../SECURITY.md).

**`luaext.use_zend_mm`.** Off by default: the Lua heap comes from `malloc`, is invisible to
PHP's accounting and is bounded only by `Limits::$memoryBytes`, so a sandbox's spike cannot
fail unrelated PHP code that shares the request. On, the Lua heap shows up in
`memory_get_usage()` and answers to `memory_limit`, and growth that PHP could not take is
refused with `MemoryLimitError` rather than aborting the request. Turn it on when `memory_limit`
must bound everything a request does, sandboxes included.

## Usage statistics

`$sandbox->stats()` returns a `SandboxStats`: a read-only snapshot, taken at the moment of
the call. It can be read while a script runs (from a host callback), after a call returns
and after it fails. It cannot be constructed by the host, it serialises to JSON with the
field names below in this order, and calling `stats()` on a closed sandbox throws
`ClosedSandboxError`. A sandbox that has run nothing reports zeros.

Most fields describe the **sandbox's life**: they only grow, across every call. The
*current* fields describe the moment of the snapshot.

| Field | Type | Unit | Scope | Counts |
|---|---|---|---|---|
| `memoryBytes` | `int` | bytes | current | Live Lua heap plus host-side buffers charged to the sandbox. |
| `peakMemoryBytes` | `int` | bytes | life | Highest `memoryBytes` reached. |
| `memoryLimitBytes` | `int` | bytes | current | The `memoryBytes` limit in force; `0` when unlimited. |
| `cpuSeconds` | `float` | seconds | life | CPU time of the thread running the script: the quantity `Limits::$cpuSeconds` bounds. Time in host callbacks is left out unless `billHostTime` is on. |
| `wallClockSeconds` | `float` | seconds | life | Wall time spent inside calls: the quantity `Limits::$wallClockSeconds` bounds. Time between calls is not counted. |
| `outputBytes` | `int` | bytes | life | Bytes the script emitted. In `OutputMode::Buffer`, `takeOutput()` refills the output budget, but it never rewinds this. |
| `outputTruncated` | `bool` | — | life | Whether any output was lost; sticky, and not reset by `takeOutput()`. |
| `liveCoroutines` | `int` | coroutines | current | Coroutines alive now. |
| `peakCoroutineDepth` | `int` | levels | life | Deepest nesting of coroutine resumes reached. |
| `modulesLoaded` | `int` | modules | life | Modules `require()` has loaded. |
| `cachedChunks` | `int` | chunks | current | Chunks held by `eval()`'s compile cache. Always `0` unless `cacheCompiledChunks` is set. |
| `vfsOperations` | `int` | calls | life | Calls that crossed into the `FileSystem` backend, including the ones `maxOperations` does not charge. A call refused for the quota is not counted. |
| `vfsBytes` | `int` | bytes | life | Bytes read and written through the virtual filesystem. |
| `vfsWallClockSeconds` | `float` | seconds | life | Wall time inside `FileSystem` backend calls, measured whether or not `billWallTime` charged it. |
| `vfsCpuSeconds` | `float` | seconds | life | CPU time inside those calls. |
| `gcCollections` | `int` | collections | life | Full collections done on demand: the script's `collectgarbage("collect")` plus any the extension forces under resource pressure. The collector's own automatic cycles are not counted. |
| `liveObjectProxies` | `int` | proxies | current | Object proxies alive inside the interpreter. |
| `luaCallsIn` | `int` | calls | life | Calls from PHP into Lua. |
| `phpCallsOut` | `int` | calls | life | Calls from Lua back into PHP. |
| `phpWallClockSeconds` | `float` | seconds | life | Wall time inside calls out to PHP (registered callables, the output callback, the module resolver), measured whether or not `billHostTime` charged it. A callback that re-enters Lua and crosses again is inside the first crossing's span, so nothing is counted twice. |
| `phpCpuSeconds` | `float` | seconds | life | CPU time inside those calls. |

For a per-call figure, take two snapshots and subtract. Recipes for recording usage are in
the [cookbook](cookbook.md).
