# Lua API reference

This is the reference for what a Lua script actually sees inside a `Sandbox` — which standard library members exist, which are LuaExt's own replacements and why, which upstream members are simply absent, how `io`/`os` map onto the host-controlled virtual filesystem, `require()` semantics, and coroutine behavior.

> The stdlib policy described here is **implemented and tested**: library exposure is assembled by LuaExt's own `luaext_openlibs.c`, which copies approved members out of a scratch table rather than scrubbing a fully-open Lua state, and `tools/audit-stdlib.php` enforces the resulting surface against committed golden files on every push.
>
> For the exact surface a default sandbox exposes, run `tools/audit-stdlib.php` — the golden files it checks are the authoritative answer, and this page is prose written to match them.

Everything here applies per-sandbox, gated by that sandbox's `Capabilities`. Two presets are referenced throughout: **Untrusted** (`new Capabilities()`, the default) and **Trusted** (`Capabilities::trusted()`). See [SECURITY.md](../SECURITY.md) for the full trust model and the reasoning behind each restriction.

## Library-by-library

| Library | Untrusted | Trusted |
|---|---|---|
| `base` (globals) | Filtered, with replacements — see below | Adds `load` (text-only; `mode = "b"` additionally requires the `loadBytecode` capability, which stays off even here). A function reader is metered against `maxSourceBytes` for everything it feeds the parser — numbers are billed at their coerced string form — and observes the timing limits between chunks |
| `coroutine` | LuaExt's own wrapper around upstream, gated by the `coroutines` capability (on by default), capped and call-scoped — see [Coroutines](#coroutines) | Same |
| `string` | Open; `string.dump` removed; `string.format("%p")` rejected | `string.dump` restored behind the `dumpBytecode` capability |
| `table` | **All members**, including `table.move` (its loops are patched to be interruptible) and `table.create` (no loop to patch — bounded by its own arguments) | Same |
| `math` | Open; `math.randomseed` replaced | Same |
| `utf8` | Open, with an interruptible scan | Same |
| `os` | LuaExt's own, **not** upstream's: `clock`, `date`, `difftime`, `time` under `osTime`; `getenv` under `osEnv` + allowlist | Same |
| `io` | LuaExt's own, **not** upstream's. The output half (`io.write`, `io.stdout`, `io.stderr`) is unconditional; the filesystem half (`io.open`, `io.lines`, handles) needs `vfs` — see [io/os emulation](#ioos-emulation) | Same |
| `package` | Upstream version **never linked into the binary**. LuaExt's replacement appears with the `require` capability and carries only `loaded`, `preload` and a read-only `path` — no `cpath`, `searchers` or `loadlib` | Same |
| `debug` | `debug.traceback` only | Adds `debug.getinfo`/`getlocal`/`getupvalue` behind `debugIntrospect` (a C-function frame is opaque: `getinfo` leaves `func` nil for one and `getlocal` returns nothing and `setlocal` (behind `debugMutate`) writes nothing and answers nil, so the extension's internal functions are never reachable; a C function passed by value is described normally); `debug.sethook` only via the separate `debugHooks` capability (mutually exclusive with a CPU *or* wall-clock limit — both must be cleared, see SECURITY.md) |

## Replaced members, and why

- **`tostring`** does not fall through to `lua_topointer` for tables/functions/userdata — printing a value never leaks its heap address.
- **`print`** writes to the sandbox's configured output sink (`OutputMode::Buffer`/`Callback`/`Discard`) instead of a process-wide stream; there is no stdout to write to inside the sandbox at all.
- **`pcall` / `xpcall`** catch `RuntimeError`-family (catchable) errors exactly like upstream, but re-raise `FatalError`-family errors (a CPU/wall-clock/memory/output limit trip, a host abort, a coroutine limit, …) instead of returning `false, err`. For `xpcall`, the message handler is not invoked at all when the underlying error is fatal — a script cannot inspect, log, or otherwise interact with a fatal error from inside its own handler. This holds even if a `<close>` handler or `__tostring` raises during the unwind; the host sees the class of the first fatal breach — including one that happens inside that `__tostring` itself — and, for callback exceptions, the original object.
- **`collectgarbage`** is restricted to `count`, `step`, `isrunning` and `collect` for untrusted scripts — `collect` is included deliberately, since collecting *more* is the safe direction; the tuning verbs are withheld because a script could otherwise defeat the sandbox's own allocator-level GC-pressure tuning. `gcControl` (granted under `Trusted`) restores the tuning verbs.
- **`math.randomseed()`** returns nothing, and requires an integer argument. Upstream Lua 5.4+ returns the seed components it derived, and its no-argument form derives them from a stack address and a clock — an information leak useful for defeating ASLR. LuaExt's replacement is `void` and refuses the no-argument form for the same reason; a script that wants a fresh sequence supplies its own number. (The generator's *initial* seed comes from the sandbox's configured seed source: a CSPRNG unless the host opted into a fixed, deterministic seed.)
- **`os.clock()`** (LuaExt's own `os`, not upstream's) is sandbox-local rather than process-wide, and its resolution is intentionally rounded to roughly 20 microseconds to avoid becoming a high-resolution timing side channel.
- **`warn`** (Lua 5.4+'s warning system) is gated behind the `warn` capability and, when enabled, routes to the same output sink rather than the process's stderr; `lua_setwarnf` is always installed by the extension so that nothing from an unconfigured warning system reaches the host process's stderr by default.
- **`lua_newstate`**'s hash-seed is supplied explicitly from the extension's own CSPRNG (or a host-provided fixed seed under `deterministic: true`) rather than Lua's own `luaL_makeseed`, which has the same address-derived-entropy property being avoided elsewhere.

## Absent entirely

These are not filtered or wrapped — they simply do not exist in a LuaExt sandbox, because the source files that implement them (`liolib.c`, `loslib.c`, `loadlib.c`, `linit.c`, `lua.c`, `luac.c`) are excluded from the build entirely. This is verified, not assumed: the linked binary carries zero references to `system()`, `tmpnam()`, `popen()`, or `setlocale()` — the code that could call them was never compiled in.

- Upstream **`io`**, **`os`**, and **`package`** as shipped by stock Lua. All three are present only as LuaExt's own hand-written tables, never as restricted views of upstream's — which is why `package` carries no `cpath`, `searchers` or `loadlib` to restrict in the first place.
- **`io.read`** and **`io.stdin`**, at every trust level and regardless of capability. A sandbox has no console to read from, and a stub that always returned `nil` would be a surface that looks like it might one day do something.
- **`loadfile`** and **`dofile`** — not reintroduced under any preset; module loading goes through `require()` instead (see below).
- **`string.format("%p")`** — rejected as an error at every trust level; it cannot be selectively filtered the way a whole library member can, since the format string itself is otherwise a normal, needed feature.

## Withheld features, and how to detect them

Withholding comes in two granularities, and they answer probes differently.

**Whole libraries** a sandbox lacks — `coroutine`, `utf8`, `require` and `package`
(both under the `require` capability), and `debug` when no debug capability is
granted — are genuinely absent: the global is `nil`. Touching one
raises a fatal `FeatureNotGrantedError` naming the capability, so the supported probe is
the one that never touches the nil:

```lua
local coroutines_enabled = (type(coroutine) == "table" and type(coroutine.create) == "function")

if coroutines_enabled then
    print("Coroutines are enabled.")
else
    print("Coroutines are not available.")
end
```

The `and` short-circuit is what makes this safe: when `type(coroutine)` is `"nil"`, the
second operand is never evaluated. The unguarded form — `type(coroutine.create)` on its
own — indexes the nil and dies.

**Withheld members of libraries that always exist** — `load`, `warn`, `string.dump`,
`os.time`/`os.date`/`os.difftime`/`os.getenv`/`os.remove`/`os.rename`, `io.open`/
`io.lines`/`io.close`, and the gated `debug.*` — are **gate stubs**: truthy functions
whose only behaviour is to raise the same fatal error, naming the member and the
capability. `type(os.getenv)` therefore answers `"function"` whether or not `osEnv` is
granted, and `pcall` cannot turn the raise into data — member presence is deliberately
not probeable in-script. Write the script for the capabilities its host grants; the host
knows them from its own configuration.

## io/os emulation

> **The `io` table has two halves, and they answer to different things.**
>
> The **output half** — `io.write`, `io.stdout`, `io.stderr` — needs no capability at all. Writing a partial line is not a storage operation, and requiring `vfs` for it would mean a script could not write without also being handed a filesystem backend. These go to the same sink as `print()`; `io.stderr` is what makes the output callback's `$isStderr` parameter true.
>
> The **filesystem half** — `io.open`, file handles, `io.lines` — needs the `vfs` capability and a `FileSystem` behind it. Writing additionally needs `vfsWrite`.

Every sandbox has an `io` table carrying the output half: `io.write` (which accepts strings and numbers and returns the table so writes chain), plus `io.stdout` and `io.stderr`, each with `:write` and a `:close` that politely refuses the way upstream's does for a standard stream. Nothing here touches storage.

With the `vfs` capability granted, that same table additionally gains the filesystem half — `io.open`, file-handle `:read`/`:write`/`:seek`, `io.lines` — with every operation routed through a C layer (path canonicalization, handle bookkeeping, quota enforcement) to a PHP `FileSystem` implementation the host supplies. Without `vfs`, those names are simply absent from the table rather than present-and-failing, so a script can test for `io.open` to discover whether it has a filesystem.

- **Path model**: a pure, virtual POSIX-style namespace rooted at `/`. `.`/`..` are resolved lexically; a path that would escape the root is an *error*, not silently clamped back to `/`. Backslash is an ordinary filename character, never a separator. NUL bytes, overlength paths, and excessively deep nesting are rejected before a backend ever sees them.
- **Quotas** (`VfsQuota`, independent of `Limits`): open-handle count, per-file and total byte caps, file count, operation count, path length/depth. **`maxOperations` is spent per sandbox CALL and refilled for the next one** — it bounds (approximately; see [configuration.md](configuration.md#vfsquota)) how much host work one call may demand, not how much a sandbox may do in its lifetime. See [docs/cookbook.md](cookbook.md) for how these interact with a real backend.
- **Read formats**: `"l"`, `"L"`, `"a"` and a byte count all behave as Lua's do, on both `:read()` and `lines()`. **`"n"` is refused**, deliberately — upstream parses a number off the stream, which means a C scanner reading an unbounded run of digits out of host-controlled data. Read bytes and use `tonumber()`.
- **Errors**: not-found, permission, and quota failures come back the conventional Lua way — `nil, message, code` — script-handleable like any other `io` error. If the backend itself throws something other than a `VfsError` (a Redis connection failure, say), that's treated as fatal and the original PHP exception is preserved and rethrown to the host; a backend outage is not something a script is expected to `pcall` around.
- **`os` replacement**: `os.clock` is sandbox-local and rounded (see above); `os.date`/`os.time`/`os.difftime` are gated behind the `osTime` capability (on by default); `os.remove`/`os.rename` route through the same VFS layer as `io`, and either one detaches any handle open on the affected paths (it never writes back: `close()`/`flush()` on a buffered handle return `nil, message` whether its bytes were written before or after, so the loss is reported to a script that closes or flushes explicitly). A handle left open is closed by the sweep at the end of the call, which drops an orphaned handle's bytes silently, and does the same when its flush hits a `VfsError` or a host error; the flush is best-effort in that way, except that a backend `write()` that calls `exit()` ends the request with the exit's status, the handles not yet flushed being released without a backend call. The write itself fails on a ranged handle, which also refuses read and seek crossings. There is no `os.execute`, `os.exit`, or `os.tmpname` — not merely hidden from scripts, but structurally absent, since `loslib.c` (the upstream implementation of all three) is excluded from the build entirely (see [Absent entirely](#absent-entirely)). Nor is there an unconditional `os.getenv` — it only exists behind the `osEnv` capability, and only for an explicitly configured allowlist of names.
- **`package` replacement**: exposes only `package.loaded` and `package.preload` (their *entries* writable the way upstream's are) and `package.path`. The table itself is read-only for real: it is a proxy whose `__newindex` raises, so `package.path = ...` or replacing `loaded`/`preload` wholesale is an error rather than a silent no-op — and none of it would change resolution anyway, which never reads the script's view. There is no `package.cpath`, `package.searchers`, or `package.loadlib` — nothing in this table can reach outside the sandbox.

## `require()` semantics

`require()` only exists at all when the `require` capability is granted (off by default in both presets — `Trusted` turns it on). When available, resolution for a module name matching `[A-Za-z0-9_.-]+` (128 characters max, no `..` segments) proceeds in order:

1. `package.loaded` — already-resolved modules, keyed by name.
2. A circular-require guard (a module that `require`s itself, directly or transitively, fails cleanly rather than recursing).
3. `Limits::maxModules` (total distinct modules a sandbox may load) and `Limits::maxRequireDepth` (nesting depth of `require` calls) are checked.
4. `package.preload` — PHP-registered loader functions (`Sandbox::preloadModule(...)`).
5. The VFS, searched along `SandboxConfig::modulePaths` (default `['/?.lua', '/?/init.lua']`) — this is the mechanism for vendoring pure-Lua libraries; see the cookbook.
6. A PHP `ModuleResolver`, as a final fallback.

Resolved source compiles via `luaL_loadbufferx` in text mode (`"t"`) unless the `loadBytecode` capability additionally allows a resolver to hand back bytecode — and a binary module then passes the same vouching as `Sandbox::compileBinary()`: a sealed blob is verified against the sandbox's `SealMode`/`bytecodeKey` before the loader sees a byte, and an unsealed blob additionally requires `luaext.allow_raw_bytecode` (see [SECURITY.md](../SECURITY.md)). A module that fails during loading is **not** cached in `package.loaded` — a subsequent `require()` of the same name gets a fresh attempt, not a cached failure.

Pure-Lua third-party libraries — including pure-Lua LuaRocks packages such as `dkjson`, `penlight`, or `inspect` — work by vendoring their source into the VFS (or a `ModuleResolver`) and letting `require()` find them there; they execute fully inside the sandbox, under the same CPU/memory/coroutine limits as the rest of the script. Binary (C) LuaRocks cannot be loaded under any configuration — see [SECURITY.md](../SECURITY.md#what-this-does-not-defend-against) for why that's an architectural property, not a missing feature.

## Coroutines

Coroutines are available by default (`coroutines` capability defaults to `true` even in the Untrusted preset) through LuaExt's own `coroutine` table — a thin wrapper around upstream's `create`/`resume`/`yield`/`status`/`running`/`isyieldable`/`wrap`, not a restricted subset of it.

- **Caps**: `Limits::maxLiveCoroutines` (default 64) bounds how many coroutines can exist at once — `coroutine.create` runs a GC step to reclaim dead coroutines before actually failing the cap. `Limits::maxCoroutineDepth` (default 16) bounds nested `resume` depth.
- **Resource accounting spans coroutines.** CPU and memory limits are sandbox-wide, not per-coroutine — a script cannot dodge a CPU limit by moving work into a coroutine. `coroutine.resume` publishes the currently-running Lua state to the watchdog so an interrupt always lands on whichever coroutine is actually executing, however deeply nested.
- **Fatal errors are not swallowable through coroutines either.** Because `resume` behaves like a `pcall` internally, both `coroutine.resume` and `coroutine.wrap` re-raise fatal errors (a tripped limit, for instance) rather than returning them as an ordinary `false, err` coroutine failure.
- **A coroutine closes itself only where it could yield.** `coroutine.close()` from inside the coroutine it names works in plain code, inside `pcall` and in a `<close>` handler, and ends the coroutine so that `resume` returns `true` with no values. Where the coroutine could not yield — in a host callback's Lua function, a `table.sort` comparator or a `__gc` finaliser — it raises the catchable error `cannot close self when non-yieldable`. The main thread cannot be closed at all.
- **A fatal ends the call, whatever a coroutine does.** A limit or host failure always ends the call, and the host receives the first one; `coroutine.resume`, `wrap`, `yield` and `close` raise it again while it is in flight.
- **Strictly call-scoped lifecycle — the core guarantee.** No suspended Lua execution state survives past the PHP call that created it. When the outermost `Sandbox::call()`/`eval()` returns — however it returns, including via an error or a timeout — every coroutine created during that call is force-closed (`<close>` variables run as part of the close). If a script stashed a coroutine reference in a global table, that reference survives only as a **dead thread value**; resuming it in a later call raises Lua's ordinary, catchable "cannot resume dead coroutine" error, not a crash or a resurrection of old state. After any call returns, a sandbox holds only plain data — nil, booleans, numbers, strings, tables, and functions — never a suspended coroutine.
- **Hard limitation: no yielding across the PHP boundary.** `coroutine.yield` called from inside a PHP callback (Lua calls a registered PHP function, which internally is still "inside" that C call, and something downstream tries to yield) raises Lua's standard "attempt to yield across a C-call boundary" error. PHP call frames cannot be suspended and resumed the way Lua frames can. Patterns that need to pause mid-callback have to restructure around this — see [docs/cookbook.md](cookbook.md#coroutine-patterns) for iterator/generator shapes that work within it.
- **No PHP-side coroutine handles.** A Lua coroutine (thread) value passed as an argument to a PHP callback, or returned from `Sandbox::call()`, converts to `ConversionError` — there is no PHP object representing a live Lua coroutine. Coroutines are an in-script control-flow tool only; anything that needs to look like background work from PHP's perspective belongs on the PHP side (amphp, ReactPHP, Fibers), not inside the Lua state. See the cookbook for the reasoning and for what patterns do fit.

## Values crossing the PHP boundary

A few conversion rules matter to anyone writing Lua that's meant to interoperate closely with `registerLibrary`/`registerObject` calls or with values returned to PHP:

- Numbers preserve Lua's own int/float distinction (`lua_isinteger`) rather than guessing from the value — there's no risk of a whole-number float silently becoming a PHP int or vice versa.
- Integer table keys use the full 64-bit range when converting from PHP; a Lua table with both a numeric key and its string form (e.g. `t[1]` and `t["1"]`) is a `ConversionError`, not a silent collision, in either direction.
- Circular references (a table that contains itself, directly or transitively) are a `ConversionError` that reports the cycle's path, not a hang or a truncated copy. Conversion recursion is capped at depth 64.
- Lua functions convert to/from `LuaFunction` objects on the PHP side. Lua threads (coroutines) do not convert at all — see above.
- A result is billed against `memoryBytes` while it is built, **per reference**: a table that shares a sub-table, or a string referenced many times, is charged each time it is expanded, so a result that expands past the headroom is refused with `MemoryLimitError`. The charge is released when conversion ends (PHP's own `memory_limit` governs the value afterwards), and a conversion that would breach `memory_limit` is refused the same way. Empty tables, reserved array slots and `LuaFunction` handles are charged what they allocate.
- A host exception that a script keeps (`pcall` returning a callback's failure) shows the script at most 8 KiB of its message. The exception object itself is charged to `memoryBytes`, and the charge is held until the exception object is really released (at the outermost return after the error value is collected, or, if an `exit()` is pending at that return, at the next outermost call or when the sandbox closes); when the sandbox cannot afford to keep it, the error degrades to a short message and the exception is released at once. "Cannot afford" starts early: the object is kept only while the ledger plus its cost stays within seven eighths of `memoryBytes`, so close to the limit a catchable host exception reaches the host as a plain `RuntimeError`, without its own class and with a shortened message, even though the budget is not yet full. This holds for an error the script never caught as well: it reaches the host as that plain `RuntimeError`. The exceptions its destructors throw are discarded rather than surfacing from the call, up to a bound of 16; past that the remainder stays pending and surfaces, and `exit()` from a destructor still ends the request.

### Arguments are strictly typed, and arity is exact

Every Lua → PHP call (a registered callable, a bound object method, a proxy method, a static, `.new`, a mapped operator) holds its arguments to the callee's declared signature under `strict_types=1` semantics **regardless of any host file's own pragma** — there is no automatic type juggling at the boundary:

- The map is one-to-one: Lua `nil`→`null`, `boolean`→`bool`, integer→`int`, float→`float`, string→`string`, table→`array`, function→`LuaFunction`, registered proxy→its original object. A declared parameter accepts exactly its type; the one sanctioned widening is PHP's own strict rule, integer → `float`. `"42"` never becomes an `int`, `2.5` (or even `3.0`) never becomes one either, and `1` is not `true`.
- Explicit `nil` is `null` and must satisfy the type (nullable or a `null` union member). *Omitting* a trailing argument is how a script gets the parameter's PHP default.
- Arity is exact: fewer arguments than required, or more than declared on a non-variadic callee, is refused — surplus arguments are never silently parked in `func_get_args()`. (Both are deliberately tighter than PHP's own engine behavior.) Variadic callees accept any surplus, and every surplus argument is type-checked against the variadic parameter.
- By-reference parameters cannot cross from Lua and are refused outright. Prefer-ref parameters (`current()`'s, `array_multisort()`'s) accept a plain value, exactly as the engine itself passes one. Enum-typed parameters are unsatisfiable from Lua (enums cross in neither direction) — accept the backing scalar and `::from()` it host-side.
- A mismatch raises a **catchable** Lua error naming the argument, the declared type, and what was given (`take: argument #1 ($value) must be of type int, string given`) — the script's mistake, named where the script can adapt. This is deliberately distinct from a `ConversionError` (a value that cannot cross at all), which stays fatal.
- `callable`-typed parameters accept only a Lua function (arriving as a `LuaFunction`) -- the only callable value a script can supply. A Lua string or table never satisfies `callable`, however PHP would resolve it (`"shell_exec"`, `{"Class", "method"}`) — the script cannot name a host function to run. A union that also lists `string` or `array` (`callable|string`) still takes that text or table through the `string`/`array` member; only the callable route is closed.
- Module loaders given to `preloadModule()` receive the module name as their first argument, per Lua's own loader convention — declare it (`fn (string $module) => ...`).

### Object proxies

A class the host passed to `registerClass()` reaches scripts as a **proxy**: an unforgeable full userdata wrapping one PHP object. `type(p)` is `"userdata"`, and there is no way to build one from Lua — a proxy only ever arrives from the host side.

- **Methods use the colon convention.** `p:method(...)` dispatches; the receiver is the wrapped object. Only methods the host exposed are visible — anything else reads as `nil` (`p.hidden == nil`), and calling a name that was never exposed fails the ordinary Lua way, catchably. `#[LuaMethod('other')]` renames a method for Lua without touching its PHP name.
- **Methods chain.** A method returning `$this`, a clone, or any other registered instance comes back as a proxy, so `p:add(2):add(3):total()` reads as it would in PHP. A subclass instance wrapping as its nearest registered ancestor still runs its own overrides.
- **Statics and the constructor live on a class table**, not on the instance: `Money.zero()`, `Money.parse("12.34")`, `Money.new(250)` — with a dot, because the table is not a receiver. Using a colon there (`Money:zero()`) is a catchable error whose message names the fix. The table is planted under the class's unqualified name unless `luaName:` says otherwise, and a class exposing only instance methods plants no table at all while still claiming its name.
- **`tostring(p)`** routes through `__toString` when the host exposed it, and otherwise gives Lua's ordinary `userdata: 0x...`.
- **Equality compares the wrapped objects, not the wrappers.** Two separate crossings of the same PHP object are `==`, even though they are distinct userdata and therefore *distinct table keys*. Comparing proxies of different classes, or a proxy against any other type, is simply `false` — the chain never raises.
- **Operators are opt-in per slot.** `#[LuaOperator(Operator::Add)]` (or the `operators:` map) backs `+`, `<`, `..` and the rest with a method. Both operands must be of the same registered class; a mixed or unmapped shape is a catchable error rather than a silent coercion. Lua derives `>` and `>=` itself by swapping the operands of `<` and `<=`.
- **Arguments obey the strict contract above**, on every door: methods, statics, `.new` and mapped operators alike.
- **A proxy is scoped to its sandbox** and to the registration that made it. After `unregister()`, instances a script already holds keep dispatching, while the class table and anything saved off it refuse — so a stale alias reports a withdrawn registration instead of reaching a reclaimed record.
- **Proxies cross coroutine boundaries freely**: one minted inside a coroutine and yielded out keeps working on the resuming side, and outlives the coroutine that made it.
