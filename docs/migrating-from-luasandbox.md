# Migrating from LuaSandbox

For code written against the PECL extension LuaSandbox (Wikimedia), which embeds Lua 5.1.
LuaExt is a rewrite and has no compatibility shim: a call site needs a rename and, in
a few places, a different way of writing the same thing. Names, parameters and defaults
below match `stubs/luaext.stub.php` and `stubs/luaext_exceptions.stub.php`.

## What changes without a compile error

Read these before the tables. Each one makes code that was correct against LuaSandbox
behave differently here.

- **Limits are on by default.** A `LuaSandbox` had no limit until a setter was called.
  `new Sandbox()` allows 32 MiB of memory, 1.0 s of CPU time, 5.0 s of wall-clock time and
  1 MiB of output, among others (all defaults: [configuration.md](configuration.md)).
  Pass `null` (zero also works) for `memoryBytes`, `cpuSeconds` or `wallClockSeconds` to
  lift one.
- **The CPU and wall-clock limits are budgets for the sandbox's life,** as `setCPULimit()`
  was, not for one call. `stats()->cpuSeconds` accumulates across calls, and once the
  limit is spent every later call fails with `CpuLimitError` until `setLimits()` raises it.
  Build a sandbox per run, or raise the limit between runs.
- **Time spent in a PHP callback is not billed by default.** LuaSandbox charged it to the
  CPU limit unless the callback paused the timer. To get that accounting, set
  `Limits::$billHostTime` to `true`; see `pauseTimers()` below.
- **Lua is 5.5.1, not 5.1.** See [Lua 5.1 to 5.5](#lua-51-to-55).
- **A callback returns one value, not an array of values.** See
  [Callbacks and values](#callbacks-and-values).
- **A PHP-side failure throws.** LuaSandbox returned `false` and raised `E_WARNING`.
- **Bytecode from LuaSandbox does not load.** See `loadBinary()` below.

## Setup, limits and usage

| LuaSandbox | LuaExt | Notes |
|---|---|---|
| `new LuaSandbox()` | `new Sandbox(new SandboxConfig(...))` | Trust and limits go into config objects at construction. |
| `LuaSandbox::getVersionInfo()` | `Sandbox::extensionVersion()`, `Sandbox::luaVersion()`, `Sandbox::features()` | `getVersionInfo()` returned an array with the keys `LuaSandbox` and `Lua` (for example `Lua 5.1.5`). Here these are two static calls, and `luaVersion()` returns `Lua 5.5.1`. `features()` reports how well this platform enforces the CPU and wall-clock limits and which capabilities this build implements. |
| `->setMemoryLimit($bytes)` / `->setCPULimit($seconds)` | `->setLimits($limits)`, with `->limits()` to read them back | **One setter, taking the `Limits` object the constructor takes.** The units are unchanged: bytes, and seconds as a float. `setCPULimit(false)` (no limit) becomes `cpuSeconds: null`. LuaSandbox had two setters; a `Limits` carries fifteen fields, and the rest had no setter there. Change one field with `$sandbox->setLimits($sandbox->limits()->with(cpuSeconds: 2.0))`. A new ceiling below current usage unwinds nothing: the next allocation or check that would exceed it is refused. `memoryBytes` also covers host-side buffers such as VFS file contents and captured output. |
| `->getMemoryUsage()` / `->getPeakMemoryUsage()` / `->getCPUUsage()` | `->stats()->memoryBytes` / `->stats()->peakMemoryBytes` / `->stats()->cpuSeconds` | **The direct getters are gone.** `stats(): SandboxStats` is the one way to read usage, in the same units as before (bytes, seconds as a float). It also reports wall-clock time, output, coroutines, modules, VFS use and host calls; every field is listed in [configuration.md](configuration.md#usage-statistics). |
| `->pauseUsageTimer()` / `->unpauseUsageTimer()` | `->pauseTimers()` / `->resumeTimers()` | Renamed. As before, pausing has an effect only inside a callback, and `pauseTimers()` returns whether the timers are now paused (`false` outside a callback). It pauses the CPU and the wall-clock timers together. As before, a callback reached through Lua that a callback re-entered cannot pause time its caller is already being charged for. Because `billHostTime` is off by default, most code can drop the calls; with it on, the callback's time counts against the limits unless the callback pauses them. |

## Running code

| LuaSandbox | LuaExt | Notes |
|---|---|---|
| `->loadString($code, $chunkName)` | `->compile($code, $chunkName): LuaFunction` | The chunk name follows Lua's convention: `=name` is shown as written, `@name` as a file name, and anything else is quoted as `[string "..."]`. The default is `=(load)`; LuaSandbox's was `''`. Throws `SyntaxError` for code that does not parse. |
| *(none)* | `->eval($code, $chunkName): array` | Compiles and runs in one call, like `loadString($code)->call()`. It recompiles each time; compile once and call the `LuaFunction` in a hot path. |
| *(none)* | `SandboxConfig(cacheCompiledChunks: true)` | `eval()` keeps the chunks it compiles, bounded by `maxCachedChunks`. It helps only a sandbox that outlives several evaluations of the same source, and it is off by default. See [performance.md](performance.md#what-the-eval-compile-cache-saves-and-when-it-saves-nothing). |
| *(none)* | `->validate($code, $chunkName): ValidationResult` | Reports whether the code parses, and on which line it does not, as data instead of an exception. Nothing runs. The sandbox's limits apply. Unlike `compile()`, a chunk name with neither `=` nor `@` is read as `@name`, so a bare name still reports a line. |
| `->loadBinary($binary, $chunkName)` | `->compileBinary($binary, $chunkName): LuaFunction` | Needs the `loadBytecode` capability, which stays off even in `Capabilities::trusted()`. **The blob must be one that `LuaFunction::dump()` made here:** `dump()` seals every blob, and `compileBinary()` verifies the seal before the loader sees it. Blobs from LuaSandbox are unsealed Lua 5.1 bytecode, so they are refused (`BytecodeIntegrityError`). Recompile them from source and dump again. To share blobs between processes, set `SandboxConfig(sealMode: SealMode::Authenticated, bytecodeKey: ...)`. Accepting unsealed blobs needs the system INI setting `luaext.allow_raw_bytecode=1`; see [SECURITY.md](../SECURITY.md). |
| `LuaSandboxFunction::dump()` | `LuaFunction::dump($strip)` | Needs the `dumpBytecode` capability. `$strip` defaults to `true`. |
| `->callFunction($name, ...$args)` | `->call($path, ...$args): array` | The name is a dotted path in both (`app.handlers.main`). A path that names nothing, or something that is not a function, throws a `RuntimeError` instead of returning `false` with a warning. `call()` and `eval()` return `list<mixed>` and are `#[\NoDiscard]`: cast to `(void)` when the result is ignored on purpose. |
| `LuaSandboxFunction::call(...)` | `LuaFunction::call(...)` / `LuaFunction::__invoke(...)` | Same convention: a list of every returned value, keyed from zero. A Lua function returned to PHP is a `LuaFunction` bound to its sandbox, as it was a `LuaSandboxFunction`. |
| *(none)* | `->preloadModule($name, LuaFunction\|callable $loader)`, `->interrupt()`, `->close()` | `require()` preloading, a host-triggered abort that is safe to call from another thread, and explicit, idempotent teardown. The loader returns the module value (not source text), and `require()` finds it before the VFS and the resolver. |

## Callbacks and values

| LuaSandbox | LuaExt | Notes |
|---|---|---|
| `->wrapPhpFunction($callable)` | `->wrapCallable($callable, ?string $name = null): LuaFunction` | Renamed. The optional `$name` labels the callable in the extension's own error messages; it does not reach Lua tracebacks or `debug.getinfo()`. A plain PHP callable or `Closure` passed as an argument is a `ConversionError`; wrap it first, or give it to Lua with `->setGlobal()`. |
| `->registerLibrary($name, $functions)` | `->registerLibrary($name, $functions)` | Same shape, three differences. (1) **Arguments are strictly typed.** LuaSandbox let the engine coerce what a script passed; here every argument is held to the declared signature under `strict_types=1` semantics, and missing and surplus arguments are refused, as a catchable Lua error. A callback that relied on coercion (`int $id` fed `"42"`) needs its script or signature changed. See [lua-api.md](lua-api.md#arguments-are-strictly-typed-and-arity-is-exact). (2) **The return value is one value** (next row). (3) **A name is claimed once:** a second registration of the same name is a `ConfigurationError`, and `->unregister($name)` releases it. Registering into a table that already exists, such as `string` or one made with `setGlobal()`, still adds to it. |
| *(callback returns `[$value]`)* | *(callback returns `$value`)* | LuaSandbox read a callback's return as an array of results, and `null` as none. Here the return value is converted to **one** Lua value: `return [$a, $b]` gives Lua one table, and `null` or no return gives one `nil` (`select('#', ...)` is `1`). Return a single value, or a table for several. |
| callback throws `LuaSandboxRuntimeError` | callback throws `RuntimeError` | A script's `pcall` catches it. Any other exception ends the script and reaches the host unchanged. |
| *(none)* | `->registerObject($name, $instance, ?array $methods = null)` | Exposes an existing object's methods through an allowlist or `#[LuaMethod]`. |
| *(none)* | `->registerClass($class, ?array $methods = null, ?string $luaName = null, ?array $operators = null)` | Instances of a registered class cross into Lua as unforgeable userdata proxies: colon-dispatched methods, statics and `.new` on a class table, chaining, `tostring()` and mapped operators. LuaSandbox had no object bridge. |

Conversions that are unchanged: `null` and `nil`, booleans, strings, and arrays and tables
(no index adjustment: a PHP list's keys start at `0`, a Lua table's at `1`). Two
differences:

- **Numbers keep their subtype.** A whole-number Lua float comes back as a PHP `float`
  (`2.0` is `float(2)`); LuaSandbox returned an `int` for it. A PHP `int` is a Lua integer
  and a PHP `float` a Lua float.
- **A table cannot hold both `t[1]` and `t["1"]`.** That is a `ConversionError`, as is a
  value with no Lua form, such as a resource or an unregistered object.

Before and after, for a callback and a call:

```php
// LuaSandbox
$sandbox->registerLibrary('app', ['double' => fn ($value) => [$value * 2]]);
$results = $sandbox->loadString('return app.double(21)')->call(); // [42]

// LuaExt
$sandbox = new Sandbox();
$sandbox->registerLibrary('app', ['double' => fn (int $value): int => $value * 2]);
$results = $sandbox->eval('return app.double(21)'); // [42]
```

## Errors

| LuaSandbox | LuaExt | Notes |
|---|---|---|
| Host-side error: `false` return and `E_WARNING` | A typed exception | Calling an undefined global, passing a value that cannot cross, and similar all throw. |
| `LuaSandboxError` and its subclasses | `LuaThrowable` interface, implemented by everything the extension throws | `LuaException` (a `\RuntimeException`) is the base of the failures of a run: `RuntimeError` (catchable by a script, with `VfsError` and `ModuleNotFoundError`) and the abstract, uncatchable `FatalError`. Catch `LuaException` where you caught `LuaSandboxError`; catch `LuaThrowable` to include host-misuse errors too. |
| `LuaSandboxRuntimeError` | `RuntimeError` | |
| `LuaSandboxFatalError` | `FatalError` | |
| `LuaSandboxSyntaxError` | `SyntaxError` | A `FatalError`, as before. |
| `LuaSandboxMemoryError` | `MemoryLimitError` | |
| `LuaSandboxTimeoutError` | `CpuLimitError` | Also new: `WallClockLimitError`, `OutputLimitError`, `CoroutineLimitError`, `HostAbortError`, `FeatureNotGrantedError`, `BytecodeIntegrityError` and `ConversionError`, all `FatalError`s. |
| `LuaSandboxErrorError` | `ErrorHandlerError` | Exists for the same case, but no code path of the extension throws it today. `PanicError` is likewise reserved. |
| `LuaSandboxError::RUN` / `SYNTAX` / `MEM` / `ERR` | *(none)* | The constants have no counterpart, and `getCode()` is always `0`. Branch on the exception class. |
| *(none)* | `SourceLimitError` | A **sibling** of `SyntaxError`, not a subclass: a chunk over `maxSourceBytes` never reaches the parser, so nothing is wrong with it and it carries no line. |
| *(none)* | `ConfigurationError`, `CapabilityError`, `ClosedSandboxError`, `ThreadAffinityError` | Host-misuse errors under the abstract `LuaLogicException` (a `\LogicException`). |

`LuaThrowable` adds `getLuaTrace()`, `getLuaTraceAsString()`, `getSandbox()`,
`getChunkName()` and `getLuaLine()`. There is no `getLuaFile()`, and `getLine()` stays
PHP's own: it reports the PHP call site, not the Lua line. The full hierarchy is in
[exceptions.md](exceptions.md).

## Profiler

| LuaSandbox | LuaExt | Notes |
|---|---|---|
| `->enableProfiler($period)` / `->disableProfiler()` | `->enableProfiler($periodSeconds)` / `->disableProfiler()` | The period is in seconds, as before. The default is `0.002` here and was `0.02`. A period of zero or less is a `ConfigurationError`. `enableProfiler()` returns `false` when this platform cannot sample. Sampling is opt-in because arming the count hook slows dispatch-bound code several times over; see [performance.md](performance.md#what-the-profiler-costs). |
| `->getProfilerFunctionReport($units)` with `LuaSandbox::SAMPLES` / `SECONDS` / `PERCENT` | `->getProfile(ProfilerUnit $unit = ProfilerUnit::Seconds): array` | The constants become the `ProfilerUnit` enum (`Samples`, `Seconds`, `Percent`); `Seconds` is still the default. Most expensive function first, as before, with two differences: **the keys are `chunk:line (name)`** (LuaSandbox put the source and line in angle brackets), so code that parses them must change; and **every value is a `float`**, `Samples` included. Seconds are each function's share of the samples scaled by the CPU time measured while sampling. The report stays readable after `disableProfiler()`. If more than 4096 functions were sampled, an extra key `[truncated: more than 4096 functions sampled]` with value `0.0` ends the array. |

## Lua 5.1 to 5.5

Scripts written for LuaSandbox run on Lua 5.1. Lua 5.5.1 changed the language; the
incompatibilities of each step are listed in section 8 of the Lua reference manual
(5.2, 5.3, 5.4 and 5.5). Those that cost scripts most:

- **Integers and floats are separate subtypes.** `10/2` is `5.0`, and `tostring(10/2)` is
  `"5.0"`, not `"5"`. `//` is integer division, `math.floor()` returns an integer, and
  `string.format("%d", 3.5)` is an error. `7 // 2` is `3`.
- **`goto` is a reserved word,** so a variable or field of that name is a syntax error.
  Bitwise operators (`&`, `|`, `<<`) exist, and `local x <const>` and `<close>` are
  accepted.
- **Several 5.1 functions do not exist:** `unpack` (use `table.unpack`), `loadstring`
  (use `load`, which needs the `compileAtRuntime` capability), `setfenv`, `getfenv` and
  `module` (use `_ENV`), `math.pow`, `math.log10`, `math.atan2`, `math.cosh`,
  `table.maxn`, `table.getn` and `newproxy`.
- **The standard library is LuaExt's own subset.** `io`, `os`, `package`, `debug` and
  `load` differ from stock Lua and are gated by capabilities; `dofile` and `loadfile` do
  not exist. LuaSandbox opened no `coroutine` library; here it is on by default, capped,
  and scoped to the call that created it, so code that worked around its absence can
  drop the workaround. A coroutine does not survive its call: a stashed one is a dead
  thread on the next call, and resuming it is Lua's ordinary, catchable error. See
  [lua-api.md](lua-api.md#coroutines) for all of it.
