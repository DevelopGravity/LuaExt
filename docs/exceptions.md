# Exceptions

Everything the extension throws implements `LuaThrowable`, and every class below lives in
`DevelopGravity\LuaExt\Exception\`. The hierarchy encodes one decision that matters more
than the names: **whether a Lua script can catch it**.

## The one distinction that matters

| | Root | A script's `pcall` | Meaning |
|---|---|---|---|
| **Catchable** | `RuntimeError` | catches it | the host said "the script is meant to handle this" |
| **Fatal** | `FatalError` | **cannot** catch it | a limit was reached, or the host failed |
| **Host misuse** | `LuaLogicException` | never reaches Lua | the *calling code* is wrong |

That split is enforced in C, not by convention. The extension replaces `pcall`, `xpcall`,
`coroutine.resume` and `coroutine.wrap` so a fatal is re-raised through every one of them —
including through a `__gc` finaliser and a `<close>` handler. The guarantee holds even if a
`<close>` handler or `__tostring` raises during the unwind: the host sees the class of the first
fatal breach — including one that happens inside that `__tostring` itself — and, for callback
exceptions, the original object. A fatal ends the call but does not stop Lua's own unwinding, so a `<close>` handler may still run script code, host callbacks included, before the host receives the error. See
[SECURITY.md](../SECURITY.md) for the nine escapes that are covered and gating.

## The hierarchy

```
Throwable
└── LuaThrowable                     (interface — everything below implements it)
    ├── LuaException                 (abstract, extends \RuntimeException)
    │   ├── RuntimeError             ← CATCHABLE inside Lua
    │   │   ├── VfsError                 the backend refused: not found, no space
    │   │   └── ModuleNotFoundError      require() found nothing
    │   └── FatalError               (abstract) ← UNCATCHABLE inside Lua
    │       ├── SyntaxError              the chunk did not parse
    │       ├── SourceLimitError         the chunk was too large to parse at all
    │       ├── BytecodeIntegrityError   a blob that could not be vouched for
    │       ├── MemoryLimitError         Limits::$memoryBytes
    │       ├── CpuLimitError            Limits::$cpuSeconds
    │       ├── WallClockLimitError      Limits::$wallClockSeconds
    │       ├── OutputLimitError         Limits::$outputBytes under Fail
    │       ├── FeatureNotGrantedError   a script touched a withheld feature: a wholly
    │       │                            absent library's global (coroutine, utf8,
    │       │                            require, debug) or a gate-stubbed member of a
    │       │                            present one (os.getenv, io.open, string.dump,
    │       │                            load, warn, the gated debug functions). Fatal
    │       │                            on purpose — policy is not probeable by call.
    │       ├── CoroutineLimitError      maxLiveCoroutines / maxCoroutineDepth
    │       ├── HostAbortError           Sandbox::interrupt(), or a VfsQuota
    │       ├── ErrorHandlerError        the error handler itself failed
    │       ├── PanicError               reserved: a panic ends the request instead
    │       └── ConversionError          a value that cannot cross the boundary
    └── LuaLogicException            (abstract, extends \LogicException)
        ├── ConfigurationError           a SandboxConfig that cannot be satisfied
        ├── CapabilityError              a call the granted capabilities forbid
        ├── ClosedSandboxError           the sandbox is closed
        └── ThreadAffinityError          called from a thread that does not own it
```

`SourceLimitError` is a **sibling** of `SyntaxError`, not a subclass, and the distinction
is deliberate: a chunk refused for exceeding `Limits::$maxSourceBytes` never reached the
parser, so there is nothing wrong with it and it carries no line. Catching `SyntaxError`
to mean "bad script" would silently swallow "script too big", which is a different problem
with a different fix.

`LuaLogicException` extends `\LogicException` because those four are bugs in the calling
code rather than conditions of the run — the same reason PHP separates the two roots.

`ConfigurationError` is also what a call into a busy sandbox raises, with the message
`This sandbox is busy: a call into it is still open in another Fiber`. A host callback that
suspends its Fiber leaves the call open, and until that call ends only the Fiber that
made it may enter the sandbox again; `interrupt()`, `isClosed()`, `stats()` and `limits()`
still answer from any Fiber. See the [cookbook](cookbook.md) for the pattern that avoids it.

## What a script reads of a host failure

A host callback, a `FileSystem` backend, a module resolver, an object method or an output callback may throw. What a script can read of it depends on the class, by the same split as above:

| The host throws | The script reads (`tostring`, `string.format("%s", ...)`, `<close>` arguments, tracebacks, anything else) |
|---|---|
| a `RuntimeError` of this extension, a `VfsError` included | its message, at most 8 KiB. A previous exception it carries is never shown |
| anything else | `a host callback failed`, whatever the message, the class, the file, the line or the previous exceptions are, and also when the message is empty |

The text of an unexpected failure may hold a credential or a path, so it stays with the host. The host loses nothing: it still gets the exception object itself, and a message it reads itself (an error value a script kept, raised again, reaches you as a `HostAbortError`) is the original text.

## Files left open at the end of a call

A script's open files are flushed to your `FileSystem` when the outermost call ends. Every open file is tried, so one backend failure does not cost another file its write. What reaches you depends on what the backend threw:

| The backend's `write()` throws | `eval()` / `call()` |
|---|---|
| a `VfsError`, or another `RuntimeError` of this extension | returns normally: nothing is left to hear it |
| anything else (a `LogicException`, a database error, a fatal exception) | throws the first of them; later ones are on its `getPrevious()` chain unless they share a previous exception with it (then they are released after the call), and no result is returned |
| `exit()`, or the Fiber running it destroyed | the request ends; the files not yet flushed are released without a backend call |

If the call had already ended with an exception (a script error, a limit, an interrupt), that exception is thrown, and the flush's exception is on its `getPrevious()` chain, unless the two share a previous exception (then the flush's is released after the call), or the flush's exception was built with the call's own as its previous (then the flush's is thrown, with the call's own beneath it).

## Exceptions from destructors

A script's dropped host objects are released when a host callback returns, at the outermost return of a call, and when a sandbox is destroyed. A destructor that throws is handled where it runs:

| When | What a destructor's exception does |
|---|---|
| a host callback returns | it is raised there, as the failure of the callback that was returning, although that callback succeeded. A `RuntimeError` is catchable by the script; any other exception ends the call; `exit()` ends the request. While Lua still runs, a fatal exception is above a catchable one in the chain, whoever threw it |
| the outermost call returns | the exception the call ended with stays on top, and what destructors throw (or the end-of-call file flush) is chained beneath it with `getPrevious()`; with no exception, it is thrown from the call. When a call is open in any sandbox of the thread (the call ran inside a callback of another sandbox, or one is suspended in a Fiber), a fatal exception is above a catchable one whichever came first. `exit()` ends the request |
| a sandbox is destroyed while an exception is on its way out | the output callback gets what is owed, then the objects the sandbox held are released one by one (the file system, the module resolver, the output callback and what it captures, the configuration, the proxies it still listed, the objects its finalisers queued); what they throw is chained as PHP chains destructors, the newest on top and the exception on its way out at the bottom. While a call into Lua is open in any sandbox of the thread (a callback of a running sandbox made and dropped this one; a call suspended in a Fiber counts, as it stays open), a fatal exception is above a catchable one whichever came first, so the script that is running cannot catch it, also when the catchable one was built around the fatal one (the fatal one is kept, the catchable one released once), and of two of a kind the newest is on top. `exit()` wins over all of them |
| a sandbox is destroyed, or `close()` is called, with nothing on its way out (including a `finally` block and a generator, where PHP has put the exception away) | what the teardown throws is chained as above, newest on top, and thrown from the place that released it, to the `catch` and `finally` of that frame's caller; the open-call rule applies to `close()` too |

An ordinary PHP object whose destructor throws while a callback is unwinding gives the script the exception the destructor threw: PHP chains it above the earlier one before the extension sees either. What leaves the callback decides by its class, whether a script's `pcall` may catch it.

Two exceptions that have a previous exception in common cannot be chained to each other. The one that ranks above is kept with the shared chain, and the other is released once without being reported: of two destructors' exceptions that both carry the same previous exception, the second is the one you catch.

## Reading a failure

`LuaThrowable` adds five accessors on top of `Throwable`:

| Method | Returns |
|---|---|
| `getLuaTrace()` | `list<array{source, what, currentLine, name, nameWhat, lineDefined}>\|null` — innermost frame first; null when the failure did not originate inside Lua |
| `getLuaTraceAsString()` | the stack formatted the way the interpreter prints it |
| `getSandbox()` | the `Sandbox`, or null once it is closed or if the failure preceded it |
| `getChunkName()` | the chunk the failure occurred in |
| `getLuaLine()` | the line **within the Lua chunk** |

**There is no `getLuaFile()`, and `getLine()` is not the Lua line.** PHP's
`Exception::getLine()` is `final`, so it cannot be overridden and always reports the PHP
call site that entered the sandbox. `getLuaLine()` exists because that is the only way to
report the other one.

**`getChunkName()` is attribution, not provenance.** A script granted `compileAtRuntime`
names its own chunks — `load(code, chunkname)` takes the name as an argument, in every Lua
embedding — so a host that logs `getChunkName()` alone is logging a value the script
chose. `getLuaTraceAsString()` is the attributable one: the full traceback still carries
the real calling frame beneath whatever the script named.

## Serialization

Everything under `LuaException` implements `__serialize`/`__unserialize`, so a failure can
survive a queue. Three things are deliberately dropped on the way out:

- **the sandbox**, because it wraps a live `lua_State`; `getSandbox()` returns null on the
  far side rather than a revived object that is not the same one;
- **`getTrace()`** and **`getPrevious()`**, because both can capture arbitrary live objects.

Coming back in, the Lua traceback is validated field by field and rejected whole if it does
not match the shape the capture path produces. `unserialize()` writes into an object
without running a constructor, and that is the one route by which a payload could otherwise
hand an exception a Lua context it never had.
