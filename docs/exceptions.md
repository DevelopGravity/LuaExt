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

What each side sees:

- **A script** sees only catchable errors: its own `error()` calls and runtime errors, a
  `RuntimeError` a host callback throws, a `VfsError` from the file system and a
  `ModuleNotFoundError` from `require()`. It reads their message.
- **Your PHP code** receives every exception as the object itself. An error the script did
  not catch reaches you as a `RuntimeError` carrying the message, or as the host's own
  `RuntimeError` subclass if a callback threw one. An error value that is not a string is
  described in the message (`table: (address hidden)`).
- **A `LuaLogicException`** reports a mistake in your code and never reaches Lua. One thrown
  from inside a host callback is not catchable by the script, like any host exception that
  is not a `RuntimeError`.

The split is enforced in C, not by convention. The extension replaces `pcall`, `xpcall`,
`coroutine.resume` and `coroutine.wrap` so a fatal is re-raised through every one of them,
and through a `__gc` finaliser and a `<close>` handler. It holds even if a `<close>` handler
or `__tostring` raises during the unwind: the host sees the class of the first fatal breach,
including one that happens inside that `__tostring`, and, for callback exceptions, the
original object.

A fatal ends the call but does not stop Lua's own unwinding, so a `<close>` handler may still
run script code, host callbacks included, before the host receives the error. See
[SECURITY.md](../SECURITY.md) for the escapes that are covered and gating.

## The hierarchy

```
Throwable
└── LuaThrowable                     (interface — everything below implements it)
    ├── LuaException                 (abstract, extends \RuntimeException)
    │   ├── RuntimeError             ← CATCHABLE inside Lua
    │   │   ├── VfsError                 the backend refused: not found, no space
    │   │   └── ModuleNotFoundError      require() found nothing, or could not load what it found
    │   └── FatalError               (abstract) ← UNCATCHABLE inside Lua
    │       ├── SyntaxError              the chunk did not parse
    │       ├── SourceLimitError         the chunk was too large to parse at all
    │       ├── BytecodeIntegrityError   a blob that could not be vouched for
    │       ├── MemoryLimitError         Limits::$memoryBytes, or PHP's memory_limit
    │       ├── CpuLimitError            Limits::$cpuSeconds
    │       ├── WallClockLimitError      Limits::$wallClockSeconds
    │       ├── OutputLimitError         Limits::$outputBytes under Fail
    │       ├── FeatureNotGrantedError   a script touched a withheld feature (see below)
    │       ├── CoroutineLimitError      maxLiveCoroutines / maxCoroutineDepth
    │       ├── HostAbortError           Sandbox::interrupt(), a nesting limit, or a VfsQuota budget
    │       ├── ErrorHandlerError        reserved: no code path throws it
    │       ├── PanicError               reserved: a panic ends the request instead
    │       └── ConversionError          a value that cannot cross the boundary
    └── LuaLogicException            (abstract, extends \LogicException)
        ├── ConfigurationError           a SandboxConfig that cannot be satisfied
        ├── CapabilityError              a call the granted capabilities forbid
        ├── ClosedSandboxError           the sandbox is closed
        └── ThreadAffinityError          called from a thread that does not own it
```

**`FeatureNotGrantedError`** is thrown when a script touches a feature its sandbox was not
granted: the global of a wholly absent library (`coroutine`, `utf8`, `require`, `package`,
`debug`), or a gate-stubbed member of a library that is present (`os.getenv`, `io.open`,
`string.dump`, `load`, `warn`, the gated `debug` functions). Merely testing an absent
library's global (`if coroutine then`) is safe; indexing it is not. The error is fatal on
purpose: policy is not probeable by call. The message names the capability.

**`HostAbortError`** covers `Sandbox::interrupt()`, the `Limits` on nesting and modules
(`maxCallDepth`, `maxModules`, `maxRequireDepth`) and the `VfsQuota` budgets a script may not
decline: `maxOperations`, `maxOpenHandles`, `maxTotalBytes` and `maxFiles`. A refusal for
`maxFileBytes`, `maxPathLength` or `maxPathDepth` is a `VfsError`, which the script can catch.

**`ErrorHandlerError` and `PanicError`** exist so the hierarchy has a name for those two
faults. Catching either catches nothing. (An error raised with so little C stack left that the extension's
own message handler could not run is a catchable `RuntimeError`, not `ErrorHandlerError`: its message says
that too little C stack was left to describe the error. See [C stack](platform-support.md#c-stack).)

**`SourceLimitError`** is a sibling of `SyntaxError`, not a subclass, and the distinction is
deliberate: a chunk refused for exceeding `Limits::$maxSourceBytes` never reached the parser,
so there is nothing wrong with it and it carries no line. Catching `SyntaxError` to mean "bad
script" does not catch "script too big", which is a different problem with a different fix.
It is the host-side refusal only: Lua's own `load()` keeps returning `nil, message` for an
oversized chunk.

**`ModuleNotFoundError`** means that `require()` has no module to run: none was found, the
source does not parse, it is larger than `maxSourceBytes`, or it is bytecode the sandbox does
not accept. The message says which, and a script can catch it. An error the module raises
while it runs, an exception the resolver throws, and a limit such as `maxModules` keep their
own class. `SyntaxError`,
`SourceLimitError` and `BytecodeIntegrityError` come from the host's own `eval()`,
`compile()` and `compileBinary()`.

**`LuaLogicException`** extends `\LogicException` because those four are bugs in the calling
code rather than conditions of the run — the same reason PHP separates the two roots.

**`ConfigurationError`** is also what a call into a busy sandbox raises, with the message
`This sandbox is busy: a call into it is still open in another Fiber`. A host callback that
suspends its Fiber leaves the call open, and until that call ends only the Fiber that made it
may enter the sandbox again; `interrupt()`, `isClosed()`, `stats()` and `limits()` still
answer from any Fiber. See the [cookbook](cookbook.md) for the pattern that avoids it.

It is also what `new Sandbox()` raises when the C stack of the thread or Fiber it runs on is too
small to hold an interpreter: the host's environment is at fault, not the script. On a small stack
a script that recurses deeply can bring it about all the same: a host callback it calls, that creates a
sandbox, may find the stack used up. See [C stack](platform-support.md#c-stack).

**`ConversionError`** is also what the host gets when too little C stack is left to convert a value it receives from
`eval()`, `call()` or `getGlobal()`; for a value it hands over (`call()` arguments, `setGlobal()`) it is a `RuntimeError`,
`C stack overflow`. While a script runs, the same shortage is its own catchable `C stack overflow` error. A value nested
deeper than `maxConversionDepth` is a fatal `ConversionError`, unless the stack runs out first.

## Reading a failure

`LuaThrowable` adds five accessors on top of `Throwable`:

| Method | Returns |
|---|---|
| `getLuaTrace()` | `list<array{source, what, currentLine, name, nameWhat, lineDefined}>\|null` — innermost frame first; null when the failure did not originate inside Lua (a closed sandbox, a chunk refused for its size) |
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

Everything under `LuaException` and `LuaLogicException` implements `__serialize` and
`__unserialize`, so a failure can survive a queue. Two things are deliberately dropped on the
way out:

- **the sandbox**, because it wraps a live `lua_State`; `getSandbox()` returns null on the
  far side rather than a revived object that is not the same one;
- **`getTrace()`** and **`getPrevious()`**, because both can capture arbitrary live objects.

The Lua traceback, the message, the code, the file and the line travel. Coming back in, the
Lua traceback is validated field by field and discarded whole if a frame has an unknown key or
a field of the wrong type. `unserialize()` writes into an object without running a
constructor, and that is the one route by which a payload could otherwise hand an exception a
Lua context it never had.

## What a script reads of a host failure

A host callback, a `FileSystem` backend, a module resolver, an object method or an output
callback may throw. What a script can read of it depends on the class, by the same split as
above:

| The host throws | The script reads (`tostring`, `string.format("%s", ...)`, `<close>` arguments, tracebacks, anything else) |
|---|---|
| a `RuntimeError` of this extension, a `VfsError` included | its message, at most 8 KiB. A previous exception it carries is never shown |
| anything else | `a host callback failed`, whatever the message, the class, the file, the line or the previous exceptions are, and also when the message is empty |

The text of an unexpected failure stays with the host. The host loses nothing: it still gets
the exception object itself, and a message it reads itself is the original text. That includes
an error value a script kept, for example in a `<close>` handler, and raised again in a later
call: it reaches you as a `HostAbortError` with the original message.

## Near a memory limit

A host exception a script holds in an error value is charged to `memoryBytes`: its message
(capped at 8 KiB) and, for a catchable `RuntimeError`, the exception object as well. The
object is kept only while the charge leaves the sandbox out of the last eighth of
`memoryBytes`, and while PHP's `memory_limit` leaves about 4 MiB of room beyond its cost.

Past that point the error is still catchable, but it carries a message of at most 128 bytes
and no object. The script, and the host if the script does not catch it, then see a plain
`RuntimeError` instead of the host's own subclass. This holds whether or not the script
catches the error. A fatal host exception is never kept on a value the script can hold, so
it always reaches you as the original object.

A request that would pass `memoryBytes` raises `MemoryLimitError`, which no script can
catch. PHP's own `memory_limit` bounds the host-side buffers a script causes and raises the
same class, naming the limit that refused. The figures, the margin and what is charged are in
[configuration.md](configuration.md).

## Files left open at the end of a call

A script's open files are flushed to your `FileSystem` when the outermost call ends. Every
open file is tried, so one backend failure does not cost another file its write, and the
order the files are flushed in is not specified. What reaches you depends on what the backend
threw:

| The backend's `write()` throws | `eval()` / `call()` |
|---|---|
| a `VfsError`, or another `RuntimeError` of this extension | returns normally: nothing is left to hear it |
| anything else (a `LogicException`, a database error, a fatal exception) | throws the first of them; later ones are on its `getPrevious()` chain unless they share a previous exception with it (then they are released after the call), and no result is returned |
| `exit()`, or the Fiber running it destroyed | the request ends; the files not yet flushed are released without a backend call |

If the call had already ended with an exception (a script error, a limit, an interrupt), that
exception is thrown, and the flush's exception is on its `getPrevious()` chain. Two cases
differ. If the two share a previous exception, the flush's is released after the call. If the
flush's exception was built with the call's own as its previous, the flush's is thrown, with
the call's own beneath it.

## Exceptions from destructors

A script's dropped host objects are released when a host callback returns, when a Lua
function that a callback called returns to it, at the outermost return of a call, and when a
sandbox is destroyed. A destructor that throws is handled where it runs:

| When | What a destructor's exception does |
|---|---|
| a host callback returns | it is raised there, as the failure of the callback that was returning, although that callback succeeded. A `RuntimeError` is catchable by the script; any other exception ends the call; `exit()` ends the request |
| a Lua function returns to the host callback that called it | it is thrown by that call, inside the callback, which may catch it. If the call failed itself, its own exception stays on top, unless only the destructor's is fatal. `exit()` ends the request |
| the outermost call returns | with no exception from the call, it is thrown from the call. With one, that exception stays on top and what destructors throw (or the end-of-call file flush) is chained beneath it with `getPrevious()`. `exit()` ends the request |
| a sandbox is destroyed while an exception is on its way out | the output callback gets what is owed, then the objects the sandbox held are released one by one; what they throw is chained as PHP chains destructors, newest on top and the exception on its way out at the bottom |
| a sandbox is destroyed, or `close()` is called, with nothing on its way out (including a `finally` block and a generator, where PHP has put the exception away) | what the teardown throws is chained the same way, newest on top, and thrown from the place that released it, to the `catch` and `finally` of that frame's caller |

The teardown releases, in this order, the file system, the module resolver, the output
callback and what it captures, the configuration, the proxies the sandbox still listed and
the objects its finalisers queued.

### Which exception is on top

- **While a call into Lua is open in any sandbox of the thread, a fatal exception is above a
  catchable one, whichever came first and whoever threw it.** The running script therefore
  cannot catch it. This covers a call that ran inside a callback of another sandbox, a sandbox
  made and dropped by such a callback, `close()`, and a call suspended in a Fiber (it stays
  open). It also holds when the catchable exception was built around the fatal one: the fatal
  one is kept and the catchable one is released once.
- **At the outermost return of a call that ended with an exception,** that exception stays on
  top, whatever the destructors threw.
- **Otherwise, of two exceptions of a kind, the newest is on top.**
- **`exit()` wins over all of them.** PHP before 8.5.13 has one exception of its own: after an
  `exit()` in a destructor that runs while a suspended Fiber is destroyed, the script goes on.
- **Two exceptions that have a previous exception in common cannot be chained to each other.**
  The one that ranks above is kept with the shared chain, and the other is released once
  without being reported: of two destructors' exceptions that both carry the same previous
  exception, the second is the one you catch.

An ordinary PHP object whose destructor throws while a callback is unwinding gives the script
the exception the destructor threw: PHP chains it above the earlier one before the extension
sees either. What leaves the callback decides by its class whether a script's `pcall` may
catch it.
