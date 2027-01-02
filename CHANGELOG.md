# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). What a major, minor or patch release is allowed to change is [the versioning policy in the README](README.md#versioning); the mechanics are that tags carry **no `v` prefix** (e.g. `1.0.0`, not `v1.0.0`), `composer.json` carries no version key, the git tag is the sole version record, and `PHP_LUAEXT_VERSION` in `php_luaext.h` must match it exactly.

## [Unreleased]

## [0.1.0-rc.4] - 2027-01-02

Changes since `0.1.0-rc.3`. Entries under **Changed** that need a change in host code or configuration come first.

### Changed

Needs action from a host:

- **PHP 8.5 and 8.6 only.** `composer.json` and the stub package require `~8.5.0 || ~8.6.0`, so PIE refuses any other PHP. See [docs/platform-support.md](docs/platform-support.md).
- **Arguments from Lua are checked against the callee's declared signature.** Every call from a script into PHP (registered callables, bound methods, proxy methods, statics, `.new`, operators) uses `strict_types=1` rules whatever the host file declares: no coercion, exact arity, no by-reference parameters. A mismatch is a catchable Lua error naming the argument. A `callable` parameter takes only a Lua function. A module loader given to `preloadModule()` receives the module name as its first argument, so declare it. A function that declares no parameters refuses any argument. Only a callee without argument information (`__call`, `__callStatic`) accepts every argument. See [docs/lua-api.md](docs/lua-api.md#arguments-are-strictly-typed-and-arity-is-exact).
- **A name belongs to one registration.** `registerLibrary()`, `registerObject()` and `registerClass()` claim their Lua global for the sandbox's lifetime; a second registration of a claimed name raises `ConfigurationError`, so give a library's entries to one call. `unregister()` releases a claim. `setGlobal()` ignores claims.
- **`SandboxConfig` refuses more invalid combinations** with `ConfigurationError`: an `osEnvAllowList` entry that is empty or holds `=` or a NUL byte (also through `with()`), and an `outputCallback` without `OutputMode::Callback`.
- **INI values are range-checked.** `luaext.hook_count` is `PHP_INI_SYSTEM` (set it in `php.ini`, not with `ini_set()`) and must be between 0 and `INT_MAX`; `luaext.watchdog_resolution_us` must be between 0 and 1000000. A value outside the range is refused.
- **`deterministic` fixes the clock.** `os.time()` and the default time of `os.date()` are 0 and `os.clock()` is 0.0. Use `!`-prefixed `os.date()` formats for output that must not depend on the time zone.
- **`Limits::$maxStringLength` applies to every string Lua builds**, wherever it is built, and to a string converted from PHP (`ConversionError`). Strings of up to 40 bytes are always allowed.
- **A binary module from a `ModuleResolver` is held to the same sealing rule as `compileBinary()`:** a sealed blob is verified against the sandbox's `SealMode`, and an unsealed one loads only where `luaext.allow_raw_bytecode` allows it. See [SECURITY.md](SECURITY.md).
- **The `package` table is read-only.** Writes to `package.path`, `package.loaded` and `package.preload` themselves are refused with a catchable error; entries of `package.loaded` stay writable. See [docs/lua-api.md](docs/lua-api.md#require-semantics).
- **`getOutput()` can raise `MemoryLimitError`**, because it copies the buffer and PHP's `memory_limit` bounds the copy. `takeOutput()` hands the buffer over without a copy.
- **A sandbox with a call open in one Fiber refuses calls from another** with `ConfigurationError`. `interrupt()`, `isClosed()`, `stats()` and `limits()` answer from any Fiber. See [docs/cookbook.md](docs/cookbook.md#coroutine-patterns).
- **A sandbox whose constructor fails is closed.** Every call on it raises `ClosedSandboxError`, and the constructor's own exception is the one the host receives. While a constructor runs, every method but `isClosed()` and the static ones, and every handle, raises `ConfigurationError`.
- **Exceptions from host code.** A script reads `a host callback failed` for an exception that is not a `RuntimeError` of this extension, and the message (at most 8 KiB) of one that is; the host always receives the original exception object. See [docs/exceptions.md](docs/exceptions.md#what-a-script-reads-of-a-host-failure).
- **Destructors and teardown.** Exceptions thrown by destructors, by the end-of-call file flush and by a sandbox's teardown are chained with `getPrevious()` by fixed rules: the exception a call ended with stays on top, a fatal exception ranks above a catchable one while Lua runs, and `exit()` ends the request. See [docs/exceptions.md](docs/exceptions.md#exceptions-from-destructors) and [docs/exceptions.md](docs/exceptions.md#files-left-open-at-the-end-of-a-call).

Other changes:

- **Finalisers and dropped host objects.** A script's `__gc` finalisers wait while a host callback is open and run when it returns, in the window where no other host frame is open. PHP objects a script dropped (proxies, callables, caught errors) are released, `__destruct` included, each time a host callback returns with no other host frame open, each time a Lua function returns to the callback that called it, and at the end of the call. An exception a destructor throws there is raised as the failure of that callback, or by that inner call. See [docs/configuration.md](docs/configuration.md) and [docs/lua-api.md](docs/lua-api.md#object-proxies).
- **PHP's `memory_limit` bounds host-side buffers.** Output, file and argument buffers and call frames are refused with `MemoryLimitError`, naming the limit that refused, when they would pass it or come within about 2 MiB of it. Within about 4 MiB of it, and in the last eighth of `memoryBytes`, a host `RuntimeError` subclass reaches the script and the host as a plain `RuntimeError` with its message, shortened if need be. See [docs/configuration.md](docs/configuration.md).
- **`pauseTimers()` inside a host service.** A pause made inside a `FileSystem` backend, a `ModuleResolver` or an output callback ends when that service returns.
- **Output is delivered in pieces.** Output a limit stopped mid-flush stays owed in order and is delivered at the next flush point in pieces of at most `outputChunkBytes`. An exception that destroys the sandbox is set aside while the output callback runs. See [docs/cookbook.md](docs/cookbook.md#capturing-or-streaming-output).
- **`SandboxStats` reports what it names.** `cpuSeconds` and `wallClockSeconds` are measured with no limit set. `outputBytes` keeps counting after `takeOutput()`, and `outputTruncated` also reports output lost to the memory budget or a failed callback. `liveCoroutines` counts coroutines that can still run. `gcCollections` counts full collections only. Module resolver calls count in `phpCallsOut`, and the bytes a `flush()` hands the backend count in the filesystem figures. Profiler seconds scale by the CPU time spent while sampling. The new `liveObjectProxies` counts proxies the interpreter holds.
- **`VfsQuota::$maxOperations` counts the operations that reached the backend**, per sandbox call. The file quota counts the files that exist; removing or renaming a file detaches the handles open on it, and `close()` or `flush()` on such a buffered handle returns `nil, message`. A buffered `"w"` open of a missing file creates the file and holds its `maxFiles` slot until it is written; a ranged one does not create it. See [docs/lua-api.md](docs/lua-api.md#io-and-os).
- **A sandbox needs C stack.** `new Sandbox()` raises `ConfigurationError` on a thread or Fiber whose stack is too small to hold one; PHP's default `fiber.stack_size` is enough. See [docs/platform-support.md](docs/platform-support.md#c-stack).
- **The order of object keys differs from run to run.** `next` and `pairs` visit keys that are tables, functions, userdata or coroutines in an order that depends on a secret of the process, also with `deterministic`. Keys that are strings and numbers are ordered as before.
- **`VfsQuota::$maxFiles` is counted from names or paths.** A `FileSystem::list()` entry that is a path is counted as well as a plain name. See [docs/cookbook.md](docs/cookbook.md#implementing-a-filesystem-backend).
- **Coroutines follow Lua 5.5.** A coroutine closes itself with `coroutine.close()` where it could yield (plain code, `pcall`, a `<close>` handler), and `resume` then returns `true` with no values; where it could not (a host callback's Lua function, a `table.sort` comparator, a `__gc` finaliser) the call raises the catchable `cannot close self when non-yieldable`. A limit or host failure always ends the call. A failing `coroutine.wrap` runs the pending `<close>` handlers, and argument errors name `thread`. File handles have `__close`, so `local f <close> = io.open(...)` works. `debug.getinfo` leaves `func` nil for a C-function level, `debug.getlocal` answers nothing for one, and `debug.setlocal` answers nil.
- **Exception classes.** The Lua trace and the sandbox of a `LuaException` and of a `LuaLogicException` sit behind private properties and are left out of serialization. `LuaFunction::dump()` raises `MemoryLimitError` when the budget refuses the dump and `RuntimeError` when the dump passes `maxStringLength`. `registerLibrary()`, `registerObject()`, `wrapCallable()`, `preloadModule()` and `eval()` with `cacheCompiledChunks` raise `MemoryLimitError` only when memory ran out, and `RuntimeError` for any other failure in the interpreter.
- **Calls from a script into PHP read the clocks less.** A registered function, an output callback, a module resolver or a `FileSystem` call takes one reading on the way out and one on the way back, for the limits and for `stats()` together, and a call from the host into the sandbox takes one when it starts. What is billed is unchanged. See [docs/performance.md](docs/performance.md#output-mode).
- **`luaext.use_zend_mm=1`** allocates the Lua heap through PHP's allocator, so it shows in `memory_get_usage()` and answers to `memory_limit`. The default is `0`: the heap is bounded by `memoryBytes` alone.
- **Vendored Lua.** Lua 5.5.1 carries patches 0011 to 0024, each behind `LUAEXT_LUA_HOOKS`; `tools/vendor-lua.sh --check` verifies the tree.
- **Building.** `config.m4` and `config.w32` declare `spl`, `json`, `hash` and `random` as dependencies, so an in-tree build initialises them first. The source archive builds without bash: `GNUmakefile` and `Makefile.dev` are left out of it, and in a checkout without `/bin/bash` the build, install, test and clean targets go to the generated `Makefile`. See [docs/platform-support.md](docs/platform-support.md).

### Added

- **Object proxies.** `registerClass()` lets instances of registered classes cross into Lua as userdata proxies with colon-called methods, statics and `.new` on a class table, `tostring()` through a marked `__toString()`, and Lua operators mapped to marked methods. `#[LuaClass]`, `#[LuaOperator]` and `Operator` declare the mapping, and `SandboxConfig::$classes` grants it at construction. See [README.md](README.md#wrapping-host-objects), [docs/lua-api.md](docs/lua-api.md#object-proxies) and [docs/cookbook.md](docs/cookbook.md#wrapping-instances-with-registerclass).
- **`unregister()`**, which releases a registered name.
- **PHP 8.6 support**, alongside 8.5.
- **A stub package**, `developgravity/lua-ext-stubs`, for IDE autocomplete and static analysis without the extension. See [README.md](README.md).
- **`RELEASE.md`** (the release steps), **`make test-opcache`** (the suite with opcache on) and **`make ci-local`** (the Linux CI jobs run locally through `act` in Docker).

### Fixed

- **Limits.** Recursion without a loop, host-side compiles (`compile()`, `validate()`, `compileBinary()`, the parse inside `eval()`), `load()` with a reader function, result conversion, and library calls that use the host are stopped by the CPU, wall-clock and interrupt limits. A breach inside a callback, or just before a call returns, is reported by that call. A sandbox whose lifetime budget is spent refuses to compile. See [docs/configuration.md](docs/configuration.md).
- **A fatal error ends the call and reaches the host as the class it breached with,** whatever a `<close>` handler, a `__gc` finaliser, an error value's `__tostring` or a host callback that catches around a nested `compile()`, `eval()` or `setGlobal()` does with the error value. A limit, a refused feature, a refused allocation and a host exception that is not a `RuntimeError` are fatal under every capability set. See [docs/exceptions.md](docs/exceptions.md).
- **A positive time limit is always a limit,** however small: `cpuSeconds` and `wallClockSeconds` hold at least one nanosecond, and only `null` and `0.0` lift them.
- **Recursion is held to the stack it runs on.** A script that recurses through the C stack gets the catchable `C stack overflow` error on every thread and Fiber where PHP knows the stack's end, also when a value on its way to or from the host needs the rest of the stack. The host's own calls raise `ConversionError` or `RuntimeError` there. See [docs/platform-support.md](docs/platform-support.md#c-stack).
- **Limits hold in a forked child.** After `pcntl_fork()` a child has its own watchdog, its sandboxes' CPU clocks and the CPU time already spent. A fork taken inside a host callback, an output callback, a module resolver or a `FileSystem` call is watched in the child. See [docs/platform-support.md](docs/platform-support.md#forking).
- **Memory accounting covers what a script makes the host hold:** converted results (per visit, to the block size PHP allocates), `LuaFunction` handles, error values, kept host exceptions, filesystem payloads and buffered file contents. A result PHP cannot hold, and a memory limit too small to build the interpreter, are refused with `MemoryLimitError`. A write refused for lack of memory raises `MemoryLimitError`, which names the budget that ran out.
- **`exit()` ends the request** when called by a `FileSystem` backend during the end-of-call flush, by a destructor, or while a sandbox is closing. Request shutdown completes, and a fatal error raised while a sandbox is destroyed leaves shutdown functions and output buffer callbacks to run as after any other fatal error.
- **Output.** A failed flush on a stdout/stderr switch raises at the write that caused it, and the pending bytes keep their channel.
- **The example playground** answers only requests from its own page. See [docs/playground.md](docs/playground.md).
- **Virtual filesystem.** Closed handles are released at once. `io.lines` returns a catchable backend failure to the script as `io.open` does. A backend that closes or re-enters the handle mid-operation is refused with the closed-file error. File offsets past the largest integer are refused as a `VfsError`.

### Known gaps

Every capability the extension defines is implemented, and `Sandbox::features()['capabilities']` reports so. What remains:

- **A script's own `__gc` functions wait while one long host callback runs** (`array_map`, `usort` or an event pump that calls a Lua function many times), so a script that makes enough tables with a finaliser there can still reach `MemoryLimitError`. The next `eval()`, `call()` or other method that allocates in the interpreter runs the waiting finalisers first. See [docs/configuration.md](docs/configuration.md).
- The **Windows build compiles and gates**, but runs only `tests/10-lua/`, the platform-neutral conformance suite. `tests/02-limits/` asserts far below Windows' ~15.6 ms scheduler tick and needs guards written against observed failures rather than guessed at.
- The **multi-threaded SAPI paths have no test coverage**: `.phpt` cannot spawn PHP threads.

## [0.1.0-rc.1] to [0.1.0-rc.3] - 2026-09-07

The first release candidates, tagged on the same day. What they contain is described in [the changelog as published with `0.1.0-rc.3`](https://github.com/DevelopGravity/LuaExt/blob/0.1.0-rc.3/CHANGELOG.md).
