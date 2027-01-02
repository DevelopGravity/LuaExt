# Security

LuaExt's purpose is running Lua code you do not trust. This document is the threat model: what the sandbox defends against, what it does not, the trust model behind both, how to report a vulnerability, and the policy that keeps found issues from regressing.

> **This threat model has not been externally audited, and an audit would be welcome.** See [reviewing this yourself](#reviewing-this-yourself) for where the interesting surface is. Everything below describes what the code is built and tested to do, not what an independent reviewer has confirmed. Where the two differ is the report worth sending. Treat it as a design specification with a growing body of test evidence behind it, not as an audited, hardened binary.
>
> The two main defenses are covered by tests: the **limits** (CPU and wall-clock through the watchdog and checks inside the interpreter, memory in the allocator, output in the sink) and the **stdlib policy** (an allow-list assembled member by member and checked against committed golden files on every push). The adversarial suite covers a script trying to catch its own limit breach through `pcall`, nested `pcall`, `xpcall`, a `__gc` finaliser and a `<close>` handler.
>
> One gap in that coverage: the **multi-threaded SAPI paths have no test coverage**. `.phpt` cannot spawn PHP threads, and the sanitizer legs build NTS php-src, so the watchdog has never run against more than one PHP thread. See [what this does not defend against](#what-this-does-not-defend-against). The [security regression policy](#security-regression-policy) is the mechanism that keeps the rest honest.

## What this sandbox is designed to defend against

**Untrusted-script CPU exhaustion.** A process-wide watchdog thread tracks per-sandbox thread-CPU time against `Limits::cpuSeconds` and raises a sticky interrupt flag when it's exceeded. Delivery is in four tiers:

1. **The interpreter itself.** The vendored interpreter checks the flag at the four back edges in `lvm.c` a loop can close through — backward jumps, numeric `for`, generic `for`, and tail calls — and at the entry of every Lua function call (`luaD_precall` in `ldo.c`, which every non-tail entry into a Lua function reaches, including calls made by `pcall`, coroutines, metamethods, sort comparators, `gsub` callbacks and finalisers). This is the primary mechanism and it costs no hook: any non-zero `hookmask` sets `ci->u.l.trap`, which makes `vmfetch` call `luaG_traceexec` on *every* instruction, measured at ~2.7× on dispatch-bound code.
2. **`LUAEXT_CHECK` in vendored Lua's long-running C loops** — pattern matching, `table.move`/`sort`/`concat`, UTF-8 scanning. This is what makes `table.move(t, 1, 2^40, 1, {})` and catastrophic backtracking interruptible.
3. **The PHP call boundary.**
4. **A count hook, only as a fallback** when the watchdog thread could not be started — where its strided clock self-check becomes the only thing that could notice an overrun.

A cross-thread `lua_sethook` is **not used**, because it is a data race: `lua_sethook` writes `L->hook`/`hookmask` non-atomically and then walks the `CallInfo` chain writing `ci->u.l.trap`, while the owning thread pushes and pops `CallInfo`s on every call. Upstream's "safe from a signal handler" note means *same-thread* safety, not cross-thread.

The flag is deliberately **sticky** — nothing clears it on raise. That is what stops a `__gc` finaliser continuing after a breach, since Lua's own `GCTM` runs finalisers under a protected call and downgrades any error to a warning. Fatal *status* is latched the same way when it is raised, and `GCTM` also stops on it, so neither a `<close>` handler nor a finaliser can replace the error in flight and have the call carry on.

A script's finalisers are called only where the limits are live. A patch to the vendored collector (0015) defers them in two situations:

- while the host works outside a call into Lua (construction, argument pushes, `setGlobal()`, result handling);
- while any host frame (callback, output callback, `FileSystem` call, module resolver) is open. That includes releasing the frame's result, its arguments and any exception it threw, because a destructor that runs there can re-enter the sandbox. It holds with `billHostTime` on or off.

The extension's own finalisers, which run no script code, may run inside a callback (patch 0022).

Deferred finalisers are released on the outermost entry into Lua after the limits are armed, or when the open frame returns into that window. A finaliser therefore only runs in the window whose fatal latch it sets: a host that catches a nested call's exception inside a callback cannot swallow a finaliser's fatal, which ends the outer call. The collector keeps running throughout, so host garbage is still reclaimed with no memory ceiling set. A looping `__gc` cannot hang the process from host-side work, including host PHP running under `billHostTime: false`. Deferred finalisers stay queued, as in the emergency collection Lua runs at the memory ceiling, and run in the next timed window.

**Untrusted-script memory exhaustion.** All Lua heap allocation goes through a custom `lua_Alloc` that enforces `Limits::memoryBytes`. VFS read/write buffers and captured script output are PHP-side memory that this allocator does not see, so LuaExt bills both against the same limit through a charge/discharge API.

Two more host-side allocations are billed the same way:

- **Result conversion.** The PHP copy of a value handed back to the host is billed per reference, so shared sub-tables and repeated strings cannot multiply it.
- **Host exceptions retained in error values.** The message a script reads from a `RuntimeError` is capped at 8 KiB and charged; for any other host exception it reads `a host callback failed`. A catchable `RuntimeError` keeps its object, charged until it is really released. A fatal exception is delivered from a per-call latch that holds at most one object, so an error value a script keeps holds only its capped message, and a second fatal in the same call is released at once. When each release happens is in [docs/lua-api.md](docs/lua-api.md#values-crossing-the-php-boundary) and [docs/configuration.md](docs/configuration.md#memory-accounting).

**Output flooding.** `Limits::outputBytes` caps total captured/streamed output. Overflow behavior is a config choice: `Truncate` keeps going with a flag set; `Fail` raises an *uncatchable* `OutputLimitError`, which `pcall` and `xpcall` do not catch.

**Filesystem escape.** The virtual filesystem is a pure, fuzzed path-normalization module rooted at `/`: NUL bytes, overlength paths, and excessive nesting depth are rejected outright, `.`/`..` are resolved lexically, and escaping the virtual root is an *error*, not a silent clamp back to `/`. Backslash is treated as an ordinary filename character, not a path separator, so Windows-style traversal tricks don't get special treatment. Backends always receive a canonical absolute path.

**Address / ASLR disclosure.** Process addresses are withheld from script code. Stock Lua exposes them in several places; LuaExt replaces or removes each: `tostring` does not call through to `lua_topointer`; `string.format("%p")` is rejected outright (it can't be filtered by policy since the format string itself is otherwise essential); `math.randomseed()` (which upstream Lua 5.4+ returns as address-derived seed components) is replaced with a void, integer-only version seeded from configuration or a CSPRNG; the Lua state is seeded from a CSPRNG through `lua_newstate`'s explicit seed parameter instead of `luaL_makeseed`, which derives its seed from addresses; and a table does not place a key that is a table, function, userdata, thread or light C function by its address, so the order `next` and `pairs` walk such keys in tells a script nothing about where the interpreter is loaded (the address is mixed with two secrets drawn once per process from the CSPRNG; patch 0024).

**Stdlib escape vectors.** `io`, `os`, and `package` are never linked into the binary as upstream ships them — not filtered post-hoc, simply absent, and replaced by a VFS-backed `io`/`os` emulation and a host-controlled `require()`. `loadlib.c`, `liolib.c`, `loslib.c`, `linit.c`, `lua.c`, and `luac.c` are excluded from the build entirely, and the vendored Lua is compiled in strict ISO C mode (no `LUA_USE_POSIX`/`LINUX`/`MACOSX`/`DLOPEN`), so `dlopen`/`popen`/`system`/`tmpnam`/`setlocale` are unreachable even at link time — confirmed, not assumed: the linked binary carries zero references to `system()`, `tmpnam()`, `popen()`, or `setlocale()`, because the code that could call them was never compiled in. This is also why binary (C) LuaRocks cannot be loaded, by architecture rather than by policy (see [what this does not defend against](#what-this-does-not-defend-against)). The `debug` library is `traceback`-only for untrusted code; the rest needs a capability: `debugIntrospect` (`getinfo`, `getlocal`, `getupvalue`), `debugMutate` (`getregistry`, `getmetatable`, `setmetatable` and the other mutating members) or `debugHooks` (`sethook`). `collectgarbage` is restricted to `collect`/`count`/`step`/`isrunning` for untrusted code — `collect` stays open because collecting *more* is the safe direction, while the tuning verbs are withheld because they would let a script defeat the allocator's own GC-pressure tuning. Two granularities of withholding, stated precisely: whole *libraries* a sandbox lacks (`coroutine`, `utf8`, `require` and `package` under the `require` capability, and `debug` with no debug capability) are genuinely absent — their globals are `nil`, and touching one raises a fatal `FeatureNotGrantedError` naming the capability. Withheld *members* of libraries that always exist (`string.dump` without `dumpBytecode`, `os.getenv` without `osEnv`, `io.open` without `vfs`, `load`, `warn`, the gated `debug.*`) are **gate stubs**: truthy functions whose only reachable behaviour is raising that same fatal error. A gate stub is not a capability — it closes over two strings and can only raise — but it does mean member-level truthiness is not a feature probe; scripts are expected to be written for the capabilities their host grants.

**Timeout-swallowing via `pcall`/`xpcall`/`coroutine.resume`.** Every exception the extension raises is either catchable or not by construction: `RuntimeError` (and its subclasses) can be caught inside Lua; the abstract `FatalError` hierarchy (`CpuLimitError`, `WallClockLimitError`, `MemoryLimitError`, `OutputLimitError`, and others) cannot be, at the language level. LuaExt's own `pcall`/`xpcall` replacements re-raise fatal errors instead of returning `false, err` — for `xpcall` specifically, the message handler is skipped entirely when the error is fatal, so a script can't inspect or suppress a timeout from inside its own handler. `coroutine.resume`/`coroutine.wrap` follow the same rule, since `resume` is effectively a `pcall` in disguise: ours re-raise fatals through every level of nested resume.

One case in that family differs from the rest. Every fatal LuaExt raises travels as an unforgeable userdata **except** a refused allocation: Lua raises `LUA_ERRMEM` carrying its own preallocated string, because building our marker would itself need to allocate. So the wrappers key on the **status** from `lua_resume`, with `LUA_ERRMEM` named explicitly, not on the error value. The status is converted back into the fatal marker rather than re-raised as a string, because re-raising would leave the enclosing protected call seeing `LUA_ERRRUN`. A nested `pcall` therefore does not catch a memory refusal, and the memory limit holds inside coroutines as the other limits do.

Nine reachable escapes are covered and gating: `pcall`, nested `pcall`, `xpcall`, `__gc` (including probing withheld features by whether later code ran), `<close>` (including a handler replacing an in-flight fatal), and — for both the CPU and the memory case — `resume`, `wrap`, nested `resume`, and `resume` inside `xpcall`.

## What this does not defend against

**A script can label its own error, but cannot change it.** An error the extension raises is an unforgeable userdata: a script cannot read it, write it, reach its metatable (`getmetatable` returns `false`), replace its metatable, or construct one — Lua has no constructor for userdata — so it cannot turn a catchable error into a fatal or the reverse. What it *can* choose, given the `compileAtRuntime` capability, is what its error is **labelled**: `load(code, chunkname)` names the chunk, so `getChunkName()` and the `source` field of a frame can say whatever the script picked. This is inherent to Lua — that argument means the same thing in every embedding — and it is attribution spoofing rather than an escape: nothing leaves the sandbox and no capability is gained. **`getLuaTraceAsString()` is the attributable one**, because the full traceback still carries the real calling frame beneath whatever the script named. A host that logs `getChunkName()` alone, and treats it as provenance, is trusting a value the script chose.

**Exception serialization drops the sandbox, and validates on the way back.** `LuaException` and everything under it implement `__serialize`/`__unserialize` so a failure can survive a queue. The sandbox reference is deliberately not carried — it wraps a live `lua_State`, and `getSandbox()` returns null on the far side rather than a revived object that is not the same one. PHP's own `getTrace()`/`getPrevious()` are dropped for the same reason: both can capture arbitrary live objects. Coming back in, the traceback is validated field by field against the shape the capture path produces and rejected whole if it does not match, because `unserialize()` writes into an object without a constructor and is the one route by which a payload could otherwise hand an exception a Lua context it never had. That matters only to a host that unserializes untrusted data — which has already lost more than a traceback — but the handler is the boundary, so it treats its input as hostile.

**Bytecode loading is unsafe even when enabled, so it is gated twice.** Lua's binary loader checks a chunk's header, buffer bounds, constant tags and string indices — and then stops. It does not validate opcodes, register indices, constant indices or jump targets, so corruption in the instruction stream reaches the VM intact. Flipping single bytes of a chunk and loading the result gives every outcome: some are refused, some run and return the right answer, some run and **silently return a wrong one**, and some **kill the process**. It gets worse with size, because the validated header is a shrinking fraction of the blob; the [cookbook](docs/cookbook.md#if-the-sandbox-is-per-request-cache-sealed-bytecode) has the figures. A *crafted* chunk is arbitrary native execution, not a parse error. There is no verifier to add — Lua has never had one.

So there are two gates, and both must be open:

- The **`loadBytecode` capability**, which stays off even under `Capabilities::trusted()` and needs an explicit `with(loadBytecode: true)`.
- The **`luaext.allow_raw_bytecode` INI setting, off by default**, which governs *unsealed* blobs for all three doors into the loader: `compileBinary()`, a `ModuleResolver` handing `require()` a binary module, and a script's own `load($bytes, name, "b")`. A resolver's sealed blobs are verified exactly as `compileBinary()`'s are. The script-side `load()` never consults a seal at all: the default seal is an unkeyed checksum that a script could compute itself, so "sealed" is never a script's permission.

**Sealed bytecode is the supported path and needs no INI change.** Everything `dump()` produces is sealed, and `compileBinary()` verifies it before the loader sees a byte. There are two modes, chosen with `SandboxConfig::$sealMode`:

- **`SealMode::Checksum`** (the default) seals with an unkeyed xxh128. It is tamper-*evident*: 128 bits catch corruption essentially always, at ~12 GB/s — 25 µs on a 297 KB blob against 1219 µs for HMAC. It needs no key, and it stops nobody deliberate, because anyone can recompute it.
- **`SealMode::Authenticated`** seals with HMAC-SHA256 over `SandboxConfig::$bytecodeKey` (≥16 bytes, from `random_bytes(32)`), compared in constant time. It adds what a checksum cannot: a blob sealed under one key will not load under another, so a bytecode store shared between processes fails **closed** rather than silently working.

A blob is always verified against the mode **the sandbox is configured for**, never the one the blob announces. Mode and key must agree at construction: a key without `Authenticated`, or `Authenticated` without a key, is refused rather than quietly resolved. Every single-byte corruption and every truncation of a sealed blob is refused, in both modes.

**What sealing does not buy.** It authenticates *origin*, not *safety*: it catches accidental corruption and tampering by anyone without the key, and it enforces "never share the bytecode store", since a blob sealed under one key will not load under another. It does **not** survive host compromise — an attacker who can read process memory has the key — and a host that stores the key beside the bytecode has authenticated nothing. LuaExt still cannot make untrusted bytecode safe, only text source.

**`debugHooks` defeats the watchdog, by design.** A host granted the `debugHooks` capability could install a competing Lua debug hook. Rather than try to make the two coexist, the extension refuses the combination outright: enabling `debugHooks` while **either** a CPU or a wall-clock limit is set throws `ConfigurationError`, at construction and again from `setLimits()`. The primary delivery path — the interrupt check compiled into the interpreter's own back edges and at every Lua function call — is hook-free and cannot be displaced, but the count hook is the fallback that carries both limits on a build where the watchdog thread failed to start, and a `debug.sethook` from script or host would replace exactly that. Refusing the combination keeps the guarantee unconditional. `Limits` carries non-zero defaults for both, so `debugHooks` is refused unless the host sets both `cpuSeconds` and `wallClockSeconds` to `null`. A sandbox with `debugHooks` cannot be bounded in time.

**Fork.** The watchdog is a thread and `fork()` does not copy threads, so the extension registers `pthread_atfork` handlers that quiesce the watchdog around the fork and rebuild it in the child (see [docs/platform-support.md](docs/platform-support.md#forking)). The CPU already spent stays spent. php-fpm's master never arms a limit, so FPM is unaffected.

A fork taken inside one of the four crossings to the host (a registered callback, an output callback, a module resolver or a `FileSystem` call) is watched in the child once that crossing returns. The details are in [docs/platform-support.md](docs/platform-support.md#forking).

Three cases are not covered:

- Host PHP that runs outside those four crossings, such as an autoloader reached from `object_init_ex` in a proxy `.new()` before the constructor's crossing. A fork there leaves the in-flight call unwatched in the child until the next crossing returns, with either value of `billHostTime`.
- A fork made by something that bypasses `pthread_atfork` (a raw `clone`/`vfork` syscall).
- In a ZTS build, sandboxes owned by other PHP threads are not serviced in the child.

**A buggy host `FileSystem` backend can still betray the sandbox.** The VFS layer canonicalizes and validates every path in C before it ever reaches the host's `FileSystem` implementation, but it cannot audit what that implementation actually *does* with a canonical path — a backend that concatenates it onto a host filesystem root incorrectly, leaks data across sandboxes, or otherwise misbehaves is outside the extension's control. There's a subtler gap worth calling out explicitly: by default (`VfsQuota::billWallTime = false`) the wall-clock deadline is *paused* for the duration of a backend call. CPU time is billed either way, and deliberately — the backend runs on the sandbox's own thread, so its CPU is the script's, and billing more rather than less is the safe direction. A backend that hangs — a stalled network call to Redis, for instance — burns no CPU while blocked, so it will not trip `WallClockLimitError` or `CpuLimitError` on its own; the call simply blocks until the backend returns, subject only to whatever timeout the backend itself enforces (or none). Hosts using a slow or externally-dependent `FileSystem` backend should set `billWallTime: true` or otherwise bound backend latency themselves.

**Timing limits neither pre-empt nor, by default, bill host callbacks.** A callable registered through `registerLibrary()`/`registerObject()` (with the output callback and a `ModuleResolver`) is the host's own trusted code, and the sandbox never interrupts it mid-flight — killing trusted code between two statements could abandon a half-committed transaction or a held lock, which is a worse outcome than the delay. By default (`Limits::$billHostTime = false`) its time is not billed either: both clocks pause for the crossing's duration, so a blocked callback outlasts every timing limit — the same trade, and the same responsibility, as `VfsQuota::$billWallTime` for filesystem backends. Only the host can bound its own code: put timeouts on your own I/O. With `billHostTime: true` host time is the script's time, and a breach inside a callback is delivered the instant it returns — the overshoot is bounded by one callback's duration. See [docs/configuration.md](docs/configuration.md#where-the-timing-limits-are-actually-checked) for the measured behavior.

**Binary LuaRocks are unsupported by architecture, not by choice.** This is a capability gap, not a vulnerability, but it's worth being explicit: because the vendored Lua is compiled with hidden symbol visibility and exports no `lua_*` symbols for a `dlopen`'d module to resolve against, and because `loadlib.c` isn't even compiled in, C-extension LuaRocks packages cannot be loaded at all — sandboxed or not. Native functionality (SQLite, HTTP, etc.) has to come from a host service exposed via `registerObject()`/`registerLibrary()` instead; see [docs/cookbook.md](docs/cookbook.md) for the pattern.

**Fixed PRNG/hash seeds require an explicit opt-in.** `SandboxConfig`'s `seed` defaults to `null`, meaning the Lua state is seeded from a CSPRNG — this is what defeats hash-flood denial-of-service attacks against Lua's table implementation. Passing a fixed `seed` is supported (for reproducible test fixtures, for example) but requires also passing `deterministic: true`, or the extension throws `ConfigurationError`. This exists so that surrendering hash-flood protection is always a conscious decision, never an accidental default.

**Thread affinity is a correctness requirement, not an attacker-facing boundary.** A `Sandbox` is pinned to the OS thread that created it; every method that uses the interpreter or its state throws `ThreadAffinityError` if called from another thread, and `interrupt()` is the one meant to be called from there. This exists to keep per-thread CPU clocks meaningful and to avoid a class of FrankenPHP worker-mode bugs — it is not itself a defense against a malicious script, since the script never controls which thread calls into it.

**Coroutines cannot suspend across the PHP boundary.** `coroutine.yield` called from inside a PHP callback trampoline (Lua → PHP function → attempted yield) raises Lua's own "attempt to yield across a C-call boundary" error. This is a documented hard limitation of the embedding, not a vulnerability, but it means coroutine-based patterns that assume they can yield through an arbitrary call stack will not work here — see [docs/cookbook.md](docs/cookbook.md) for patterns that do.

**The multi-threaded SAPI paths are untested.** The watchdog is designed for one process-wide thread servicing sandboxes owned by many PHP threads — FrankenPHP and other worker SAPIs run several per process — and its purity rules exist for exactly that: the slot holds only a `luaext_irq *`, and `luaext_watchdog.c` includes neither `php.h` nor `lua.h`, so it cannot reach a `zend_object`, module globals, or a TSRM context even by accident. A CI job enforces that structurally.

What has **no test coverage** is the behaviour under real concurrency. `.phpt` cannot spawn PHP threads, and the sanitizer legs build NTS php-src, so pool contention, cross-thread slot recycling, and the MSHUTDOWN join have never been exercised against more than one PHP thread. The design is reasoned; it is not demonstrated. Hosts running a threaded SAPI should treat this as the least-proven part of the extension, and should build a sandbox per request rather than caching one across worker threads — a `Sandbox` picked up by a different thread throws `ThreadAffinityError` by design.

**A script cannot make a host `callable` parameter run a function it merely names.** A Lua string or table never satisfies `callable`, however PHP would resolve it (`"shell_exec"`, `{"Class", "method"}`); only a Lua function (a `LuaFunction`, the only callable a script can supply) does. The one exception is a parameter whose declared type includes `string`, `array` or `mixed`, or that has no declared type: there the host asked for the data and must not call it. Internal functions that take callables inside data (`preg_replace_callback_array`, `ob_start`) fall under this exception, so do not register them directly for scripts.

**Handing a sandbox to its own script defeats every limit it has.** This is the one failure mode where the host, not the script, is the vulnerability — and it is not guarded against.

Every limit in this extension is enforced in C, below anything a script can reach. But `Sandbox` is an ordinary PHP object, and the callback bridge will expose any callable a host registers. So both of these hand a script the controls:

```php
$sandbox->registerObject('box', $sandbox, ['takeOutput', 'interrupt']);  // direct
$sandbox->registerLibrary('u', [                                         // indirect, via capture
    'go' => fn () => $sandbox->setLimits($sandbox->limits()->with(cpuSeconds: 3600.0)),
]);
```

A script holding such a callable can raise its own ceilings (`setLimits()` through a closure), call `takeOutput()` in a loop to keep refilling the output budget in `OutputMode::Buffer` (see [docs/cookbook.md](docs/cookbook.md#capturing-or-streaming-output)), or abort the call with `interrupt()`. `close()` is refused while a call is open. None of that is an escape from the sandbox in the memory-safety sense; it is the host having granted authority it did not mean to grant.

**There is deliberately no check for this** beyond the explicit allowlist `registerObject()` always needs. An `instanceof Sandbox` guard in `registerObject()` would not cover a closure passed to `registerLibrary()`, which must accept closures over host state: that is the point of the callback bridge. A partial guard would let a host believe the case was handled, which is worse than a documented gap.

The rule is short: **never let the sandbox object, or anything closing over it, cross into the script.** Expose services, not the machinery that bounds them.

## Trust model

Trust is expressed as a single `Capabilities` value object, not a global setting or an implicit default tied to configuration elsewhere:

- **`new Capabilities()` is the untrusted baseline.** Every flag defaults closed except `coroutines`, `osTime`, `debugTraceback`, and `utf8`. There is no separate "safe mode" toggle to remember to set — the constructor's defaults *are* the safe mode.
- **`Capabilities::trusted()`** is a preset, not a different code path: it's a static constructor that flips `compileAtRuntime`, `dumpBytecode`, `require`, `vfs`, `debugIntrospect`, `gcControl`, and `warn` to `true`. It deliberately does **not** flip `loadBytecode`, `debugMutate` or `debugHooks`: those stay closed under every preset and need an explicit `with(...)` override, because each has an unconditional cost described above (bytecode that is unsafe even when enabled, watchdog defeat). It does not flip `vfsWrite` either, so reading the host's store and modifying it are separate decisions: `Capabilities::trusted()->with(vfsWrite: true)`. `vfs` needs a `FileSystem` backend, so a trusted sandbox must be given one.
- **`with(...$overrides)`** clone-with semantics apply on top of either preset, so a host can start from `trusted()` and still withhold, say, `warn`, or start from the untrusted default and withhold `coroutines` from a script that must not use them.

Limits (`Limits`, `VfsQuota`) are configured independently of trust — a trusted script still runs under a memory ceiling and CPU budget unless the host explicitly raises or removes them.

## Reporting a vulnerability

**Two private channels. Please do not open a public issue.**

- **GitHub** — [private vulnerability reporting](https://github.com/DevelopGravity/LuaExt/security/advisories/new) is enabled on this repository (Security → Report a vulnerability). Preferred: it threads the conversation, tracks whether it has been answered, and produces an advisory when it is fixed.
- **Email** — <security@developgravity.com>, if you would rather not use GitHub.

Encrypted reports are welcome. The key for that address is committed to this repository as [`security-disclosure.asc`](security-disclosure.asc), so you can encrypt without trusting a keyserver lookup:

```
Develop Gravity LLC - Security Disclosure <security@developgravity.com>
ed25519, created 2026-01-28
D3AE BBF0 BA59 370F 4CE7  BFB3 C916 7C4A 7A3A 671A
```

Verify it against the fingerprint above before use — a key file in a repository is only as trustworthy as the repository, and the fingerprint is what a second channel can confirm.

**What to include.** The version or commit, the platform, and something that reproduces it — a `.phpt`, a script, or a description precise enough to write one. A reproduction is worth more than a severity rating; the classification is our job and the reproduction is the part only you have.

### Best effort, and no bounty

LuaExt is **open source, maintained by Develop Gravity LLC on a best-effort basis**. It is not a commercial product, there is no support contract behind it, and nobody is paid to be on call for it. That is the honest frame for everything in this section.

Two things follow from it, and both are better said than inferred:

- **No reward, bounty, or payment is offered for any report**, and none will be. If you are looking for paid work, this is not that. Credit in the changelog and in the fix's commit is offered gladly to anyone who wants it.
- **Response is best effort**, in the ordinary sense of the phrase: reports are taken seriously and acted on, but by people doing it around other work rather than to a contracted schedule.

### Scope

**In scope:** everything under [what this sandbox is designed to defend against](#what-this-sandbox-is-designed-to-defend-against) — a script escaping its CPU, wall-clock, memory or output budget; reaching the host filesystem; leaking a process address; loading bytecode past both gates; swallowing a fatal through `pcall`, a coroutine, a finaliser or a `<close>` handler. Anything under `src/`, including the patches this project applies to the vendored interpreter, is ours.

**Not in scope, and please report it upstream instead:** a bug in the Lua language or its interpreter that reproduces against **stock Lua 5.5.1**. Those belong to [the Lua maintainers](https://www.lua.org/bugs.html), who fix them for everyone rather than for this one embedding; a fix landing there reaches us through `tools/check-lua-upstream.sh` and the vendoring script. The distinction is a practical one, and `tools/bench-vm.sh` builds a stock tree if you need to check which side of it you are on — if stock Lua does it too, it is Lua's; if only this build does, it is ours and we want to hear.

Also out of scope: the failure modes documented under [what this does not defend against](#what-this-does-not-defend-against). Those are known, deliberate and written down — most of all handing a sandbox to its own script, which is a host mistake the extension states plainly that it does not guard.

### What to expect

There has been **no external audit**, and the project is maintained on a best-effort basis. Rather than promise a response time nobody is staffed to honour: reports are read as soon as they are seen, and you will get an acknowledgement telling you whether it is being worked on. If a report goes unanswered for two weeks, assume it was missed and send it again — that is a likelier explanation than it being ignored. A GitHub advisory is the surer of the two channels for exactly that reason: it shows you its own state.

Disclosure timing is yours to set; say what you want in the report. Absent anything else, the intent is to fix first and publish the fix with the reproduction, because the adversarial suite below is append-only and a finding that lands there stays covered forever.

## Reviewing this yourself

**Community review is wanted, not merely tolerated.** A sandbox nobody has attacked but its author is a sandbox with one person's blind spots in it, and the fastest way to find those is somebody else reading the same code with different assumptions. There is no bounty and no NDA — the code is MIT, the tests are in the tree, and everything below reproduces from a checkout.

Where the interesting surface actually is, roughly in the order a reviewer would get value from it:

- **`third_party/lua-5.5.1/patches/`** — the twenty-four patches applied to the interpreter, each guarded by `LUAEXT_LUA_HOOKS`. This is the smallest diff with the largest consequence: `tools/vendor-lua.sh --check` proves the tree is the pinned tarball plus exactly these, and building with the guard at `0` reproduces stock Lua.
- **`src/luaext_openlibs.c`** — the standard-library allow-list, assembled member by member into a scratch table rather than scrubbed from an open state. `tests/golden/stdlib/exposed.txt` is the committed surface; `tools/audit-stdlib.php` regenerates it.
- **Interrupt delivery** — `src/luaext_timers.c` and `src/luaext_watchdog.c`, plus the back-edge checks in the patched `lvm.c` and the call-entry check in the patched `ldo.c`. The question worth asking is whether a script can outrun, outlive or disarm a limit.
- **The boundary** — `src/luaext_phpcall.c` and `src/luaext_convert.c`, where untrusted values become host values and back.
- **`tests/03-adversarial/`** — read this first if you want to know what has already been tried. It is append-only, and every entry is an attack that either was a real defect or was judged plausible.

Reproducing the existing assurance takes three commands: `make dev` builds and runs the suite plus every gate, `make build-debug` turns Lua's own API checks and the internal assertions on (some defects only segfault there), and `make fuzz` runs the libFuzzer targets under ASan and UBSan. `CONTRIBUTING.md` covers the debug-PHP build, which is the only one whose allocator reports leaks.

**The thin spots, stated so you do not have to find them by surprise:** the multi-threaded SAPI paths have no test coverage at all; Windows runs only the language-conformance subset in CI, so the limit suites have never executed there; `PanicError` and `ThreadAffinityError` have no behavioural tests; and `ErrorHandlerError` has no reachable path, which `tests/03-adversarial/a-raising-tostring-cannot-fail-the-error-handler.phpt` pins. Those are the places to look first.

If a review turns up nothing, that is worth saying too — a second pair of eyes reporting "I tried X, Y and Z and they held" is useful information, and we will record it here.

## Security regression policy

- `tests/03-adversarial/` is **append-only**. Every security finding — whether from internal review, a sanitizer or fuzzer crash, or an external report through the process above — lands as a permanent `.phpt` reproducing the attack *before* its fix is merged. A fix without a corresponding adversarial test that would have caught it is not considered complete.
- Sanitizer legs (ASan, UBSan, and a separate TSan run specifically targeting the watchdog and `tests/02-limits/`) are **merge-gating**, not advisory. A PR that introduces a sanitizer finding does not merge.
- Every release rebuilds from its own tag and is gated on that build: the version in `src/php_luaext.h` has to match the tag, the Windows DLLs have to compile and pass the language-conformance suite, and `pie install <tag>` has to produce a loadable extension on Linux, macOS and Windows before the draft is published. The merge gates above have already run on every commit the tag contains.
- Stated so it is not mistaken for coverage: there is no scheduled long-running fuzz pass — `fuzz.yml` is a short per-PR regression over the one fuzzable target, `fuzz/fuzz_vfs_path.c` — and the adversarial and limit suites gate on Linux and macOS only, for the Windows reason given under "The thin spots" above.
- The stdlib surface exposed under each `Capabilities` preset is checked against a committed golden-file expectation (`tools/audit-stdlib.php`); any new member introduced by a future Lua point release that isn't already in the expectation file fails CI until a human reviews and explicitly approves it. New stdlib surface is not exposed by default: a member such as `table.move` is only offered because the patched, interruptible implementation exists.
