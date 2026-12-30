# Configuration

Everything a host chooses when it builds a `Sandbox`, in one place. Names, defaults and
types below match `stubs/luaext.stub.php` exactly, and `tools/check-docs-api.php` fails
the build if they drift.

`SandboxConfig` is the single argument to `new Sandbox()`. Every field has a default, so
`new Sandbox()` is a complete, untrusted, fully-bounded interpreter.

Trust is a single object, `Capabilities`, passed inside `SandboxConfig`. The default constructor (`new Capabilities()`) *is* the untrusted baseline — there is no separate "safe mode" flag to forget. `Capabilities::trusted()` is a preset that flips some flags; individual flags can always be overridden with `with()` regardless of preset.

| Capability | Untrusted default | `trusted()` | Notes |
|---|---|---|---|
| `loadBytecode` | `false` | `false` | Stays off even when trusted — see [SECURITY.md](../SECURITY.md). Must be opted into explicitly with `with()`. |
| `compileAtRuntime` (Lua-visible `load()`) | `false` | `true` | |
| `dumpBytecode` | `false` | `true` | |
| `require` | `false` | `true` | Resolution order is `package.loaded` → cycle guard → limits → `package.preload` → the VFS along `modulePaths` → `ModuleResolver`. |
| `vfs` / `vfsWrite` | `false` / `false` | `true` / `false` | Write access is a separate flag even when trusted. Both need a `FileSystem`, and `vfsWrite` cannot be granted without `vfs` — it widens read access rather than replacing it. |
| `coroutines` | `true` | `true` | On by default in both presets, capped by `maxLiveCoroutines`/`maxCoroutineDepth`, and strictly call-scoped. |
| `osTime` | `true` | `true` | |
| `osEnv` (+ allowlist) | `false` | `false` | |
| `debugTraceback` | `true` | `true` | |
| `debugIntrospect` | `false` | `true` | |
| `debugMutate` | `false` | `false` | Never flipped by a preset. |
| `debugHooks` | `false` | `false` | Defeats the watchdog by design; enabling it while a CPU **or** wall-clock limit is set throws `ConfigurationError` — both are delivered through the interpreter hook `debug.sethook` would displace. Never flipped by a preset. |
| `utf8` | `true` | `true` | |
| `gcControl` | `false` | `true` | |
| `warn` | `false` | `true` | |

> **Every flag in this table gates real behaviour and is covered by tests.** To check what this build implements, ask the feature map:
>
> ```php
> Sandbox::features()['capabilities']['vfs']; // true in this build
> ```
>
> It covers every boolean capability and reports whether *this build implements it*, which is a different question from whether a `Capabilities` object will accept it. `vfs` and `vfsWrite` are refused at construction without a `FileSystem` — that is a rule about configuration, not a statement about what is built.

`Limits` (defaults shown) caps resource use independent of trust level:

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

`memoryBytes` also covers PHP-side allocations made on a script's behalf: the copy made while a result is converted for the host (released when conversion ends) and the host exceptions a script retains in error values: the message (capped at 8 KiB) of every kept error, plus the object of a catchable `RuntimeError` (kept only while the total stays within seven eighths of `memoryBytes`; beyond that the error carries a shortened message and no object, whether or not the script ever caught it). The object is also not kept when PHP's `memory_limit` leaves less than about 4 MiB of room beyond its cost, whatever `memoryBytes` says. A fatal host exception is not kept on any error value a script can hold; the one object the call needs for delivery is held outside the script's reach until the outermost call returns.

A script's finalisers (`__gc`) wait while a host callback is running, and run when it returns, in the window where no other host frame is open; there the sandbox also collects in full first when its own budget or PHP's `memory_limit` is nearly spent, so a script that calls a host function in a loop, or hands a host loop a Lua function that returns before the next call, does not reach `MemoryLimitError` for memory it no longer holds. The window is skipped, and the finalisers wait for the next one, while a callback that called back into Lua, a `FileSystem` call or the module resolver is still open, and a collector the script stopped is not restarted. A host callback that itself calls a Lua function many times (`array_map` or `usort` with a Lua comparator, an event pump) stays open for the whole loop, and no window comes. Inside it the finalisers of the extension's own that touch no script value (the error values a script caught, the callables and the proxies it dropped) run as the collector reaches them, and the PHP objects behind them are released, `__destruct` included, each time a Lua function the callback called returns to it; what waits is billed against `memoryBytes` until it is released, so it never grows memory the budget does not see. Your script's own `__gc` functions still wait until the callback returns, and so do the values queued behind one of them in the same collection cycle: Lua calls finalisers newest-marked first, so an owner whose `__gc` uses a host value it holds is called before that value is finalised, and the extension keeps that order. A later cycle starts afresh, so one waiting `__gc` does not hold back the host values dropped after it. What does remain is the script's own finalisers: each waits, with its memory, and so do the host values queued behind it in its own cycle, so a script that makes enough tables with a `__gc` inside one long callback, or drops host values in the same cycle as such a table, can still reach `MemoryLimitError` although it keeps little; a larger `memoryBytes`, or splitting the work over several calls, avoids it. At the next `eval()`, `call()`, `compile()`, `validate()`, `compileBinary()`, `LuaFunction` call or `dump()`, or any other method that allocates in the interpreter (`getGlobal()`, `setGlobal()`, `wrapCallable()`, the `register…()` methods, `unregister()`, `preloadModule()`), when the ledger stands near its limit and finalisers are waiting, they run first, and the host objects they queued are released (a destructor there can throw, close the sandbox or call `exit()`, and the call that follows is then not run; one that suspends its Fiber leaves the objects still to be released in that Fiber until it is resumed or destroyed, billed against `memoryBytes` and not seen by a call another Fiber makes meanwhile), inside that call's limits (a `__gc` that loops is stopped by them, and the call ends with the limit error), with the budget raised by 64 KiB for that run alone. A `__gc` that keeps what it makes cannot raise the budget for anything later: the ledger never stands above the limit by more than the 64 KiB, and a script that does this to itself can need one call for each finaliser that waits. A collector the script stopped is not restarted, so the sandbox it filled stays full.

PHP's own `memory_limit` bounds the host-side memory a script can cause (output and file buffers, the arguments of a call into the host, a converted result) whatever `memoryBytes` says, because `memoryBytes` may be set above what PHP has left. Such a request is refused with `MemoryLimitError`, and the error names the limit that refused. The check keeps a margin of about 2 MiB: when PHP is within that of its limit, calls that need any memory of their own (any host call, with or without arguments, a first `print()`, an `io.open()`) are refused too, so a host that sizes `memory_limit` close to its own working set should leave that much room above it.

### Where the timing limits are actually checked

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
and a callback that calls `resumeTimers()` opts its own frame back in.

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

## VfsQuota

Filesystem access has its own budget, independent of `Limits` and applied before a backend
is ever called. Every field is enforced — see
[tests/06-vfs/quotas-bound-what-a-script-can-demand.phpt](../tests/06-vfs/quotas-bound-what-a-script-can-demand.phpt),
which drives each one at the bound it names.

| Field | Default | Bounds |
|---|---:|---|
| `maxOpenHandles` | 16 | file handles open at once |
| `maxFileBytes` | 1 MiB | the size of any one file |
| `maxTotalBytes` | 8 MiB | bytes buffered across all handles |
| `maxFiles` | 128 | files that may exist in the namespace (a removed file frees its slot, as does the target a rename replaces; handles open on either path stop writing back) |
| `maxOperations` | 10000 | charged calls into the backend **per sandbox call** (see below for what is not charged) |
| `maxPathLength` | 255 | the canonical path, in bytes |
| `maxPathDepth` | 16 | path components |
| `billWallTime` | `false` | whether time inside a backend call counts against the wall clock |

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
