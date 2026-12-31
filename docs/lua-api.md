# Lua API reference

This is the reference for what a Lua script sees inside a `Sandbox`: which standard functions exist and which are withheld, where they differ from upstream Lua 5.5, how values cross to and from PHP, how host objects look to a script, and when `__gc` finalisers and PHP destructors run. It is written for people who write scripts and for hosts who decide what to offer them.

Everything here applies per sandbox and depends on that sandbox's `Capabilities`. Two presets recur:

- **Untrusted** is `new Capabilities()`, the default. It grants `coroutines`, `osTime`, `debugTraceback` and `utf8`, and nothing else.
- **Trusted** is `Capabilities::trusted()`. It adds `compileAtRuntime`, `dumpBytecode`, `require`, `vfs`, `debugIntrospect`, `gcControl` and `warn`. It never grants `loadBytecode`, `vfsWrite`, `osEnv`, `debugMutate` or `debugHooks`.

[SECURITY.md](../SECURITY.md) has the trust model and the reasoning behind each restriction; [configuration.md](configuration.md) has every capability and limit.

The exact surface is recorded in `tests/golden/stdlib/exposed.txt`: every name a script can reach, once per capability preset and once for each single-capability change from Untrusted. `php tools/audit-stdlib.php --check` compares a build with those files, and CI runs it. Upstream members that no capability exposes are in `tests/golden/stdlib/withheld.txt`. The standard library is assembled by `luaext_openlibs.c`, which copies approved members out of a scratch table; it never scrubs a fully open Lua state.

## Library by library

| Library | What a script sees |
|---|---|
| base | `assert`, `collectgarbage`, `error`, `getmetatable`, `ipairs`, `next`, `pairs`, `pcall`, `print`, `rawequal`, `rawget`, `rawlen`, `rawset`, `select`, `setmetatable`, `tonumber`, `tostring`, `type`, `xpcall`, `_G` and `_VERSION` (`"Lua 5.5"`). `print`, `tostring`, `pcall`, `xpcall` and `collectgarbage` are LuaExt's own, see [Replaced members](#replaced-members). `load` needs `compileAtRuntime`, `warn` needs `warn` (both are [gate stubs](#withheld-features-and-how-to-detect-them) without it). `dofile` and `loadfile` never exist |
| `coroutine` | LuaExt's own wrapper, present with the `coroutines` capability (on by default). Capped and call-scoped, see [Coroutines](#coroutines) |
| `string` | All upstream members. `string.dump` needs `dumpBytecode`. `string.format("%p")` is rejected |
| `table` | All members, `table.create` and `table.move` included. The loops of `table.move` are interruptible; `table.create` has no loop and is bounded by its own arguments |
| `math` | All upstream members except the removed compatibility functions (`pow`, `atan2`, `cosh`, `sinh`, `tanh`, `log10`). `math.randomseed` is replaced |
| `utf8` | Present with the `utf8` capability (on by default). The scan is interruptible |
| `os` | LuaExt's own, not upstream's: `clock` (always), `date`, `difftime`, `time` (`osTime`, on by default), `getenv` (`osEnv` and an allowlist), `remove` and `rename` (`vfs`, and `vfsWrite` to call them). See [io and os](#io-and-os) |
| `io` | LuaExt's own, not upstream's. `io.write`, `io.stdout` and `io.stderr` always exist. `io.open`, `io.lines`, `io.close` and file handles need `vfs`. See [io and os](#io-and-os) |
| `package` and `require` | Present with the `require` capability, off in Untrusted. Upstream's `package` is never linked into the binary; LuaExt's carries only `loaded`, `preload` and a read-only `path`. See [`require()`](#require-semantics) |
| `debug` | Present when any debug capability is granted, which Untrusted does through `debugTraceback`. See [debug](#debug) |

### debug

Each member belongs to one capability. A member whose capability is not granted exists as a gate stub.

| Capability | Members |
|---|---|
| `debugTraceback` | `traceback` |
| `debugIntrospect` | `getinfo`, `getlocal`, `getupvalue` |
| `debugMutate` | `setlocal`, `setupvalue`, `upvalueid`, `upvaluejoin`, `getregistry`, `getmetatable`, `setmetatable`, `getuservalue`, `setuservalue` |
| `debugHooks` | `sethook`, `gethook` |

`debug.debug` never exists. `debugHooks` is refused while a CPU or a wall-clock limit is set: both must be `null` (see [configuration.md](configuration.md) and [SECURITY.md](../SECURITY.md)). `debugMutate` ends the sandbox's guarantees: `debug.getregistry` alone hands a script the interpreter's registry.

A C function's frame is opaque. `getinfo` leaves `func` nil for a level that is a C function, `getlocal` returns nothing there, and `setlocal` writes nothing and answers nil, so the extension's internal functions are never reachable. A C function passed by value is described normally. `getupvalue`, `setupvalue`, `upvalueid` and `upvaluejoin` refuse a C function.

## Replaced members

- **`tostring`** never prints a heap address. A table, function, thread or userdata shows as `table: (address hidden)`, `function: (address hidden)`, `thread: (address hidden)` or `userdata: (address hidden)`, with a `__name` metafield in place of the type word. `io.stdout` and `io.stderr` show as `file (stdout)` and `file (stderr)`, and a VFS handle as `file (<path>)`.
- **`print`** writes to the sandbox's output sink (`OutputMode::Buffer`, `Callback` or `Discard`), not to a process-wide stream. There is no stdout to write to.
- **`pcall` and `xpcall`** catch the `RuntimeError` family like upstream, but re-raise the `FatalError` family (a CPU, wall-clock, memory or output limit, a host abort, a coroutine limit, ...) instead of returning `false, err`. For `xpcall`, the message handler is not called at all when the error is fatal: a script cannot inspect, log or otherwise touch a fatal error from its own handler. This holds when a `<close>` handler or `__tostring` raises during the unwind: the host sees the class of the first fatal breach, including one inside that `__tostring`, and, for callback exceptions, the original object. See [exceptions.md](exceptions.md).
- **`collectgarbage`** accepts `count`, `step`, `isrunning` and `collect`. `collect` stays open on purpose: collecting more is the safe direction. The tuning verbs (`stop`, `restart`, `incremental`, `generational`, `param`) raise an error naming `gcControl`, because a script could otherwise defeat the sandbox's own allocator-level GC-pressure tuning. `gcControl` (granted under Trusted) allows them. An unknown option is an ordinary argument error.
- **`math.randomseed`** takes one argument with an integer value and returns nothing. Upstream Lua 5.4 and later returns the seed components it derived and, with no argument, derives them from a stack address and a clock, which is an information leak. LuaExt refuses the no-argument form (a script that wants a fresh sequence supplies its own number). The generator's initial seed comes from `SandboxConfig::$seed`, or from a CSPRNG when none is set; a fixed seed needs `deterministic: true`.
- **`os.clock()`** is sandbox-local rather than process-wide, and rounded to about 20 microseconds so it is not a high-resolution timing source. With `deterministic: true` it reports 0 and `os.time()` and `os.date()` default to epoch zero (use `!`-prefixed `os.date` formats to stay independent of the host's time zone).
- **`pairs` and `next`** walk string keys in an order that depends on the sandbox's seed (integer keys by their value), and keys that are tables, functions, userdata, threads or light C functions in an order that depends on a secret of the process, so it differs from one process to the next, `deterministic: true` or not.
- **`warn`** needs the `warn` capability. Every message goes to the output sink, prefixed `Lua warning: ` and ended with a newline; nothing reaches the process's stderr. Warnings are always on: the control messages `"@on"` and `"@off"` are swallowed and switch nothing.
- **`load`** (Untrusted: gate stub; needs `compileAtRuntime`) compiles text only. Without the `loadBytecode` capability the mode argument is forced to `"t"`, so a binary chunk is refused (`attempt to load a binary chunk (mode is 't')`) and a text chunk loads whatever mode was asked. With `loadBytecode`, `mode = "b"` is honoured, and an unsealed binary chunk also needs `luaext.allow_raw_bytecode` (see [SECURITY.md](../SECURITY.md)). A string chunk and a function reader's output are both held to `Limits::$maxSourceBytes`; a refusal comes back as `nil, message`. A reader is metered for everything it feeds the parser (numbers are billed at their coerced string form), and the timing limits are observed between chunks.
- **`io.write`** returns the `io` table, not the output file as upstream does, so `io.write("a"):write("b")` still chains. `io.stdout:write` and `io.stderr:write` return their own handle.
- **`require`** returns one value, the module. Upstream returns a second, the loader data.

## Absent entirely

These do not exist in a LuaExt sandbox at any trust level. The source files that implement them (`liolib.c`, `loslib.c`, `loadlib.c`, `linit.c`, `lua.c`, `luac.c`) are excluded from the build, and the linked binary carries no reference to `system()`, `tmpnam()`, `popen()` or `setlocale()`.

- Upstream's **`io`**, **`os`** and **`package`**. LuaExt's are hand-written tables, never restricted views of upstream's, which is why `package` has no `cpath`, `searchers` or `loadlib`.
- **`io.read`**, **`io.stdin`**, **`io.input`**, **`io.output`**, **`io.type`**, **`io.popen`** and **`io.tmpfile`**. A sandbox has no console to read from, and a stub that always returned `nil` would look like it might one day do something.
- **`os.execute`**, **`os.exit`**, **`os.tmpname`** and **`os.setlocale`**.
- **`loadfile`** and **`dofile`**. Module loading goes through `require()`.
- **`string.format("%p")`**, rejected as an error at every trust level. A whole member can be filtered; one format specifier of a needed function cannot.

## Withheld features and how to detect them

Withholding comes in two granularities, and they answer probes differently.

**Whole libraries** a sandbox lacks are genuinely absent: the global is `nil`. These are `coroutine` (no `coroutines`), `utf8` (no `utf8`), `require` and `package` (both need `require`) and `debug` (no debug capability). Touching one raises a fatal `FeatureNotGrantedError` naming the capability, so the supported probe never touches the nil:

```lua
local coroutines_enabled = (type(coroutine) == "table" and type(coroutine.create) == "function")

if coroutines_enabled then
    print("Coroutines are enabled.")
else
    print("Coroutines are not available.")
end
```

The `and` short-circuit makes this safe: when `type(coroutine)` is `"nil"`, the second operand is never evaluated. The unguarded `type(coroutine.create)` indexes the nil and dies.

**Withheld members of libraries that always exist** are **gate stubs**: truthy functions whose only behaviour is to raise the same fatal error, naming the member and the capability. They are `load`, `warn`, `string.dump`, `os.getenv`, `os.remove`, `os.rename`, `os.time`, `os.date` and `os.difftime` (when their capabilities are missing), `io.open`, `io.lines`, `io.close` (without `vfs`) and the ungranted `debug.*` members. `type(os.getenv)` therefore answers `"function"` whether or not `osEnv` is granted, and `pcall` cannot turn the raise into data. Member presence is deliberately not probeable in a script. Write the script for the capabilities its host grants; the host knows them from its own configuration.

## io and os

The `io` table has two halves that answer to different things.

**The output half** needs no capability: `io.write`, `io.stdout` and `io.stderr`. Writing a partial line is not a storage operation, and requiring `vfs` for it would hand every script that prints a filesystem backend. `io.write` takes strings and numbers. `io.stdout` and `io.stderr` each have `:write` and a `:close` that refuses the way upstream's does for a standard stream (`nil, "cannot close a standard file"`). All three go to the same sink as `print()`, and the sink flushes on a channel change so interleaved writes keep their order. `io.stderr` is what makes the output callback's `$isStderr` parameter true. Nothing here touches storage.

**The filesystem half** needs the `vfs` capability and a `FileSystem` behind it: `io.open`, file handles (`:read`, `:write`, `:seek`, `:close`, `:flush`, `:lines`), `io.lines`, `io.close`, `os.remove` and `os.rename`. Every operation goes through a C layer (path canonicalisation, handle bookkeeping, quota enforcement) to the PHP `FileSystem` the host supplies. Writing needs `vfsWrite` as well.

Without `vfs`, `io.open`, `io.lines` and `io.close` exist as gate stubs: calling one raises a fatal `FeatureNotGrantedError`, so a script cannot detect a missing filesystem by testing for the names (see [Withheld features](#withheld-features-and-how-to-detect-them)). With `vfs` but not `vfsWrite`, `io.open` in a write mode returns `nil, "the sandbox may not write files"`, writing to a handle opened for reading returns `nil, "the file is not open for writing"`, and `os.remove` and `os.rename` raise a fatal `FeatureNotGrantedError` naming `vfsWrite`.

- **Path model.** A pure, virtual POSIX-style namespace rooted at `/`. `.` and `..` are resolved lexically; a path that would escape the root is an error, not silently clamped to `/`. Backslash is an ordinary filename character, never a separator. NUL bytes, overlength paths and excessively deep nesting are rejected before a backend sees them.
- **Quotas.** `VfsQuota` is independent of `Limits`: open handles, per-file and total bytes, file count, operation count, path length and depth. `maxOperations` is spent per sandbox call and refilled for the next one; it bounds, approximately, how much host work one call may demand, not what a sandbox may do in its lifetime. See [configuration.md](configuration.md#vfsquota) for every field, which breaches are fatal and which a script can catch, and [cookbook.md](cookbook.md) for how they interact with a real backend.
- **Read formats.** `"l"`, `"L"`, `"a"` and a byte count behave as Lua's do, on `:read()` and on `lines()`. `"n"` is refused with an argument error, deliberately: upstream parses a number off the stream, which means a C scanner reading an unbounded run of digits out of host-controlled data. Read bytes and use `tonumber()`. Using a handle after `:close()` raises `attempt to use a closed file`.
- **Errors.** A refusal (not found, a read-only sandbox, a write to a read handle, or a `VfsError` or other `RuntimeError` of this extension thrown by the backend) comes back the conventional Lua way for a script to handle: `nil, message`, with no third value. A path or mode that cannot be used, and a range past `maxFileBytes`, raise a catchable error instead. A backend `VfsError`'s message is the message the script reads. Any other exception the backend throws (a Redis connection failure, say) ends the call and reaches the host as thrown; a backend outage is not something a script is expected to `pcall` around.
- **`os.remove` and `os.rename`** go through the same layer as `io`. They report success unless the backend refuses with a `VfsError`; the extension does not check that the file exists first. Either one detaches any handle open on the affected paths: a detached handle never writes back, and `close()` or `flush()` on a buffered one returns `nil, message` whether its bytes were written before or after, so a script that closes or flushes explicitly learns of the loss.
- **Handles left open.** A handle still open when the outermost call ends is flushed then, every one in turn, so one handle's failure never costs the next its write. A detached handle's bytes are dropped silently, and a `VfsError` or other `RuntimeError` from the backend is not reported, since no script is left to hear it. What reaches the host when the backend throws something else, and in which order exceptions are chained, is in [exceptions.md](exceptions.md#files-left-open-at-the-end-of-a-call). A backend `write()` that calls `exit()` ends the request with the exit's status. The write itself fails on a ranged handle, which also refuses read and seek crossings.
- **`os` time functions.** `os.clock` is sandbox-local and rounded (see [Replaced members](#replaced-members)). `os.date`, `os.time` and `os.difftime` need `osTime` (on by default).
- **`os.getenv`** exists only behind `osEnv`, and only answers for the names in `Capabilities::$osEnvAllowList`; any other name returns `nil`.

## `require()` semantics

`require()` exists only when the `require` capability is granted: off in Untrusted, on under Trusted. Resolution of a module name proceeds in order:

1. `package.loaded`, the already-resolved modules keyed by name.
2. A circular-require guard. A module that requires itself, directly or transitively, fails cleanly rather than recursing.
3. The limits: `Limits::maxModules` (total distinct modules a sandbox may load) and `Limits::maxRequireDepth` (nesting depth of `require` calls).
4. `package.preload`, the PHP-registered loader functions (`Sandbox::preloadModule(...)`).
5. The VFS, searched along `SandboxConfig::modulePaths` (default `['/?.lua', '/?/init.lua']`). This is how pure-Lua libraries are vendored; see the [cookbook](cookbook.md).
6. A PHP `ModuleResolver`, as the final fallback.

A module name matches `[A-Za-z0-9_.-]+`, is at most 128 bytes, and contains no `..` anywhere; anything else is refused before a search. Loaders given to `preloadModule()` receive the module name as their first argument, per Lua's loader convention, so declare it (`fn (string $module) => ...`).

Resolved source compiles in text mode unless the `loadBytecode` capability additionally lets a resolver hand back bytecode. A binary module then passes the same vouching as `Sandbox::compileBinary()`: a sealed blob is verified against the sandbox's `SealMode` and `bytecodeKey` before the loader sees a byte, and an unsealed blob also needs `luaext.allow_raw_bytecode` (see [SECURITY.md](../SECURITY.md)). A module that fails while loading is not cached in `package.loaded`: a later `require()` of the same name gets a fresh attempt, not a cached failure.

The `package` a script sees is a read-only proxy over three fields: `loaded`, `preload` and `path` (the `modulePaths` joined with `;`, for display). Reading them works; `pairs(package)` lists nothing. Any assignment to `package` itself (`package.path = ...`, replacing `loaded` or `preload` wholesale) raises an error, and `getmetatable(package)` is `false` with `setmetatable` refused. The entries of `package.loaded` and `package.preload` are writable the way upstream's are. Nothing a script does to `package.path` changes resolution, which reads the host's configuration. There is no `package.cpath`, `package.searchers` or `package.loadlib`, so nothing in this table can reach outside the sandbox.

Pure-Lua third-party libraries, including pure-Lua LuaRocks packages such as `dkjson`, `penlight` or `inspect`, work by vendoring their source into the VFS (or a `ModuleResolver`) and letting `require()` find them. They run fully inside the sandbox, under the same CPU, memory and coroutine limits as the rest of the script. Binary (C) LuaRocks cannot be loaded under any configuration; see [SECURITY.md](../SECURITY.md#what-this-does-not-defend-against) for why that is architectural, not a missing feature.

## Coroutines

Coroutines are available by default: the `coroutines` capability is `true` even in Untrusted. The `coroutine` table is LuaExt's own thin wrapper around upstream's `create`, `resume`, `yield`, `status`, `running`, `isyieldable`, `wrap` and `close`, not a restricted subset.

- **Caps.** `Limits::maxLiveCoroutines` (default 64) bounds how many coroutines exist at once. At the cap, `coroutine.create` first runs a full collection to reclaim dead coroutines, and fails only if that does not bring the count down. `Limits::maxCoroutineDepth` (default 16) bounds nested `resume` depth.
- **Accounting spans coroutines.** CPU and memory limits are sandbox-wide, not per coroutine, so a script cannot dodge a CPU limit by moving work into one. `coroutine.resume` publishes the running Lua state to the watchdog, so an interrupt always lands on whichever coroutine is executing, however deeply nested.
- **Fatal errors are not swallowable through coroutines.** `resume` behaves like a `pcall` internally, but both `coroutine.resume` and `coroutine.wrap` re-raise a fatal error (a tripped limit, for instance) instead of returning an ordinary `false, err`.
- **A fatal ends the call, whatever a coroutine does.** A limit or host failure always ends the call, and the host receives the first one. `coroutine.resume`, `wrap`, `yield` and `close` raise it again while it is in flight.
- **A coroutine closes itself only where it could yield.** `coroutine.close()` from inside the coroutine it names works in plain code, inside `pcall` and in a `<close>` handler, and ends the coroutine so that `resume` returns `true` with no values. Where the coroutine could not yield (a host callback's Lua function, a `table.sort` comparator, a `__gc` finaliser) it raises the catchable error `cannot close self when non-yieldable`. The main thread cannot be closed, and neither can a normal coroutine (one that has resumed another).
- **Call-scoped lifecycle.** No suspended Lua execution state survives the PHP call that created it. When the outermost `Sandbox::call()` or `eval()` returns, however it returns (success, error or timeout), every coroutine created during that call is force-closed, and `<close>` variables run as part of the close. A coroutine reference a script stashed in a global survives only as a dead thread value; resuming it in a later call raises Lua's ordinary, catchable `cannot resume dead coroutine`, not a crash or a resurrection of old state. After any call returns, a sandbox holds only plain data (nil, booleans, numbers, strings, tables and functions), never a suspended coroutine.
- **No yielding across the PHP boundary.** `coroutine.yield` from inside a PHP callback (Lua calls a registered PHP function, and something downstream tries to yield) raises Lua's standard `attempt to yield across a C-call boundary`. PHP frames cannot be suspended and resumed the way Lua frames can. Patterns that need to pause mid-callback must restructure around this; [cookbook.md](cookbook.md#coroutine-patterns) has iterator and generator shapes that work within it.
- **No PHP-side coroutine handles.** A coroutine (thread) value passed to a PHP callback or returned from `Sandbox::call()` raises `ConversionError`; there is no PHP object for a live Lua coroutine. Coroutines are an in-script control-flow tool. Work that should look like background work from PHP's side belongs on the PHP side (amphp, ReactPHP, Fibers). The cookbook has the reasoning and the patterns that fit.

## Values crossing the PHP boundary

These rules matter to a script that works with `registerLibrary()` and `registerObject()` functions, or with values returned to PHP.

- **Numbers** keep Lua's own integer/float distinction (`lua_isinteger`) rather than being guessed from the value, so a whole-number float never silently becomes a PHP int or the reverse.
- **Table keys.** Integer keys use the full 64-bit range when converting from PHP. A Lua table that holds both a numeric key and its string form (`t[1]` and `t["1"]`) raises `ConversionError`, not a silent collision, in either direction.
- **Cycles.** A table that contains itself, directly or transitively, raises a `ConversionError` that reports the cycle's path, not a hang or a truncated copy. Conversion depth is capped by `Limits::$maxConversionDepth` (default 64).
- **Functions** convert to and from `LuaFunction` objects on the PHP side. **Threads** (coroutines) do not convert at all; see [Coroutines](#coroutines).
- **A result is billed against `memoryBytes` while it is built, per reference.** A table that shares a sub-table, or a string referenced many times, is charged each time it is expanded, so a result that expands past the headroom is refused with `MemoryLimitError`. The charge is released when conversion ends (PHP's own `memory_limit` governs the value afterwards), and a conversion that would breach `memory_limit` is refused the same way. Empty tables, reserved array slots and `LuaFunction` handles are charged what they allocate.
- **A host exception a script keeps** (`pcall` returning a callback's failure) shows the script at most 8 KiB of its message, and only for a `RuntimeError` of this extension; the text of any other is `a host callback failed`. Close to the memory limit the script and the host get a plain `RuntimeError` with a shortened message instead of the host's own class. A `RuntimeError` a destructor throws while such an error is released is discarded, up to a bound of 16; any other exception a destructor throws ends the call, and `exit()` ends the request. The rules are in [exceptions.md](exceptions.md#what-a-script-reads-of-a-host-failure), [Near a memory limit](exceptions.md#near-a-memory-limit) and [Exceptions from destructors](exceptions.md#exceptions-from-destructors); the figures are in [configuration.md](configuration.md).
- **The kept exception object is charged to `memoryBytes`.** The charge is held until the object is really released: when the next host callback returns after the error value is collected, or at the outermost return; if an `exit()` is pending at that return, at the next outermost call or when the sandbox closes.

### Arguments are strictly typed, and arity is exact

Every Lua to PHP call (a registered callable, a bound object method, a proxy method, a static, `.new`, a mapped operator) holds its arguments to the callee's declared signature under `strict_types=1` semantics, regardless of any host file's own pragma. There is no automatic type juggling at the boundary.

- **The map is one to one.** `nil` is `null`, `boolean` is `bool`, integer is `int`, float is `float`, string is `string`, table is `array`, function is `LuaFunction`, and a registered proxy is its original object. A declared parameter accepts exactly its type; the one sanctioned widening is PHP's own strict rule, integer to `float`. `"42"` never becomes an `int`, `2.5` (or even `3.0`) never becomes one either, and `1` is not `true`.
- **`nil` and omission.** An explicit `nil` is `null` and must satisfy the type (nullable, or a `null` union member). Omitting a trailing argument is how a script gets the parameter's PHP default.
- **Arity is exact.** Fewer arguments than required, or more than a non-variadic callee declares, is refused; surplus arguments are never silently parked in `func_get_args()`. Both are deliberately tighter than PHP's own engine. A variadic callee accepts any surplus, and every surplus argument is checked against the variadic parameter. A user function that declares no parameters still refuses any. A function with no argument information accepts every argument unchecked: a `__call` or `__callStatic` method, the closure `Closure::fromCallable()` makes from one, and an extension function registered without argument information.
- **By reference and enums.** By-reference parameters cannot cross from Lua and are refused outright. Prefer-ref parameters (`current()`'s, `array_multisort()`'s) accept a plain value, exactly as the engine itself passes one. Enum-typed parameters are unsatisfiable from Lua, because enums cross in neither direction: accept the backing scalar and call `::from()` host-side.
- **A mismatch is a catchable Lua error** naming the argument, the declared type and what was given (`take: argument #1 ($value) must be of type int, string given`; `add expects at least 1 argument(s), 0 given`). It is the script's mistake, named where the script can adapt. This is deliberately distinct from a `ConversionError` (a value that cannot cross at all), which stays fatal.
- **`callable` parameters** accept only a Lua function, which arrives as a `LuaFunction`, the only callable value a script can supply. A Lua string or table never satisfies `callable`, however PHP would resolve it (`"shell_exec"`, `{"Class", "method"}`), so a script cannot name a host function to run. A union that also lists `string` or `array` (`callable|string`) still takes that text or table through the `string` or `array` member; only the callable route is closed.

### Object proxies

A class the host passed to `registerClass()` reaches scripts as a **proxy**: an unforgeable full userdata wrapping one PHP object. `type(p)` is `"userdata"`, `getmetatable(p)` is `false`, and a script cannot build one; a proxy only arrives from the host side.

- **Methods use the colon convention.** `p:method(...)` dispatches, and the receiver is the wrapped object. Only methods the host exposed are visible: anything else reads as `nil` (`p.hidden == nil`), and calling a name that was never exposed fails the ordinary Lua way, catchably. `#[LuaMethod('other')]` renames a method for Lua without touching its PHP name.
- **Methods chain.** A method returning `$this`, a clone or any other registered instance comes back as a proxy, so `p:add(2):add(3):total()` reads as it would in PHP. A subclass instance wraps as its nearest registered ancestor and still runs its own overrides.
- **Statics and the constructor live on a class table**, not on the instance: `Money.zero()`, `Money.parse("12.34")`, `Money.new(250)`, with a dot because the table is not a receiver. A colon there (`Money:zero()`) is a catchable error whose message names the fix. The table is planted under the class's unqualified name unless `luaName:` says otherwise. A class that exposes only instance methods plants no table but still claims its name.
- **`tostring(p)`** routes through `__toString` when the host exposed it, and otherwise gives `userdata: (address hidden)`.
- **Equality compares the wrapped objects, not the wrappers.** Two separate crossings of the same PHP object are `==`, although they are distinct userdata and therefore distinct table keys. Comparing proxies of different classes, or a proxy with any other type, is `false`; the chain never raises.
- **Operators are opt-in per slot.** `#[LuaOperator(Operator::Add)]` (or the `operators:` map) backs `+`, `<`, `..` and the rest with a method. Both operands must be of the same registered class; a mixed or unmapped shape is a catchable error, not a silent coercion. Lua derives `>` and `>=` itself by swapping the operands of `<` and `<=`, so `>=` needs the `<=` slot mapped.
- **Arguments obey the strict contract above** on every door: methods, statics, `.new` and mapped operators.
- **A proxy is scoped to its sandbox** and to the registration that made it. After `unregister()`, instances a script already holds keep dispatching, while the class table and anything saved off it (`local new = Money.new`) refuse, so a stale alias reports a withdrawn registration instead of reaching a reclaimed record.
- **Proxies cross coroutine boundaries freely.** One minted inside a coroutine and yielded out keeps working on the resuming side, and outlives the coroutine that made it.

## Garbage collection, finalisers and destructors

A proxy a script no longer holds is released by its PHP object's last reference, so a PHP `__destruct` runs only after the Lua collector has finalised the proxy, and then at the next release point described here. A script's own `__gc` functions are a different thing: the collector runs them, subject to the rules below.

### When a host callback returns

Dropped objects are released, and waiting finalisers run, each time a host callback returns. A loop over host objects therefore frees them as it goes, not only when the outermost call ends.

- The same moment runs the script's `__gc` finalisers that were refused while a callback was running. When PHP's `memory_limit` is nearly spent it first collects in full, as the outermost return does, so objects behind proxies the script dropped are freed before the next call needs the room.
- **When the window is skipped.** The release is skipped, and the object waits for the next one, while another host frame is open (a callback that called back into Lua, a `FileSystem` call, the module resolver), while a script finaliser is running, and while the call is already ending with an error.
- **A failing callback opens the window too**, when its exception is one a script may catch (a `RuntimeError`), so a loop of failing calls (a retry, a validation) releases what it drops as it goes. That exception is held aside while the finalisers and destructors run and is put back on top, with what they threw chained beneath it, unless something they threw is fatal, which is then on top. A callback whose exception ends the call leaves the queue to the outermost return.
- **When the call ends with an exception**, what is still queued is released as the call returns. The exception the host receives stays the one the call ended with, and what a destructor threw there is chained under it as `getPrevious()`.
- **Time.** The time a destructor takes is treated like callback time: with `billHostTime` off (the default) it is not billed to the script, with it on it is.
- **What a destructor may do.** It may call `eval()` on the same sandbox (a nested call) or `close()` (refused as from a callback). One that calls `exit()` ends the request, and no later destructor runs after it.
- **What a destructor throws** is raised at that point as the failure of the callback that was returning, although that callback succeeded. A `RuntimeError` is catchable, so a script that retries on error repeats a call that worked; anything else ends the call. After one release leaves an exception, the destructors still queued wait for a later callback or the outermost return, so one exception never hides another. See [exceptions.md](exceptions.md#exceptions-from-destructors) for how exceptions chain.

### Inside one long callback

A host function that calls a Lua function many times (`array_map`, `usort`, an event pump) stays open for the whole loop. The same release happens each time such a call returns to the callback, so `__destruct` runs there, between two of its calls.

- **A destructor's exception** is thrown by the call that returned, where the callback may catch it. If that call had failed itself, its own exception stays on top with the destructor's chained under it, unless the destructor's is fatal (not a `RuntimeError`) and the call's own is not: while Lua still runs, a fatal exception is always on top, whoever threw it, and the other stays reachable through `getPrevious()`. The same holds for what a destructor throws as the callback gives back the receiver, bound object and closure it ran on.
- **The callback keeps its own references.** The callback, and the frames above it, hold references to the receiver, the bound object and the closure they run on, so a script that releases them by hand during the call (under `debugMutate`) does not free them under the method that is running. They are released when it returns.
- **Skipped** while a `FileSystem` call or the module resolver is open, and in the same states as the window above.
- **A script's own `__gc` functions are not run there.** They wait for the callback to return, and the finalisation of the host values queued behind one of them in the same collection cycle waits with them, so an owner's `__gc` finds the proxy, callable or error value it holds. Host values of a later cycle are not held back.

For the memory a waiting finaliser holds and what happens at the next call, see [configuration.md](configuration.md).
