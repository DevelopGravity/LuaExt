<?php

/**
 * Exception hierarchy of the luaext extension.
 *
 * Two families matter to callers:
 *
 *  - RuntimeError and its subclasses are ordinary script-level failures. A Lua
 *    script may catch them with pcall, and a host callback throws one to raise
 *    an error the script is meant to handle.
 *  - FatalError and its subclasses are not catchable inside Lua. The sandbox
 *    re-raises them through its own pcall, xpcall and coroutine.resume, so a
 *    script cannot swallow a limit breach or a host failure.
 *
 * The remaining classes report host misuse and never cross into Lua.
 *
 * Note: gen_stub.php rejects `declare` and `use` statements, so this file has
 * neither; cross-namespace names are written in full. Typing is governed by the
 * generated arginfo, not by a strict_types declaration here.
 *
 * @generate-class-entries
 */

namespace DevelopGravity\LuaExt\Exception;

/**
 * Implemented by everything this extension throws, so a host can catch the lot
 * with a single clause.
 */
interface LuaThrowable extends \Throwable
{
    /**
     * The Lua call stack at the point of failure, innermost frame first.
     *
     * @return list<array{
     *     source: string,
     *     what: string,
     *     currentLine: int,
     *     name: ?string,
     *     nameWhat: string,
     *     lineDefined: int
     * }>|null Null when the failure did not originate inside Lua.
     */
    public function getLuaTrace(): ?array;

    /** The Lua call stack formatted the way the interpreter prints it. */
    public function getLuaTraceAsString(): string;

    /** Null once the sandbox has been closed or the failure preceded it. */
    public function getSandbox(): ?\DevelopGravity\LuaExt\Sandbox;

    /** Chunk in which the failure occurred. */
    public function getChunkName(): ?string;

    /**
     * Line within the Lua chunk.
     *
     * Distinct from getLine(), which reports the PHP file that entered the
     * sandbox.
     */
    public function getLuaLine(): ?int;
}

/**
 * Base class for failures originating inside a sandbox.
 */
abstract class LuaException extends \RuntimeException implements LuaThrowable
{
    /**
     * @var list<array<string, mixed>>|null Backs getLuaTrace(). Written only
     * by the extension; declared so property access control applies to it —
     * get_object_vars() from foreign scope must not see it.
     */
    private ?array $luaTrace = null;

    /**
     * @var \DevelopGravity\LuaExt\Sandbox|null Backs getSandbox(). Written
     * only by the extension and dropped by __serialize().
     */
    private ?\DevelopGravity\LuaExt\Sandbox $luaSandbox = null;

    /**
     * Serialize without the sandbox.
     *
     * A sandbox wraps a live `lua_State`, so it cannot cross a process boundary
     * and is dropped here — `getSandbox()` returns null on the far side, which is
     * the honest answer rather than a revived object that is not the same one.
     * The Lua traceback survives as plain data, so a queued job that failed
     * inside Lua can still be inspected where it lands.
     *
     * PHP's own `getTrace()` and `getPrevious()` are NOT preserved: both can
     * capture arbitrary live objects — including the sandbox — and keeping them
     * would make serialization fail exactly where it is most needed.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array {}

    /**
     * Restore from {@see self::__serialize()}.
     *
     * Treats its input as hostile, because `unserialize()` writes into an object
     * without going through any constructor: a traceback whose shape does not
     * match what the sandbox produces is discarded whole rather than
     * partially honoured.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void {}

    /** @inheritDoc */
    public function getLuaTrace(): ?array {}

    /** @inheritDoc */
    public function getLuaTraceAsString(): string {}

    /** @inheritDoc */
    public function getSandbox(): ?\DevelopGravity\LuaExt\Sandbox {}

    /** @inheritDoc */
    public function getChunkName(): ?string {}

    /** @inheritDoc */
    public function getLuaLine(): ?int {}
}

/**
 * Base class for host misuse of the API.
 *
 * These report a mistake in the calling PHP code rather than a failure of the
 * script. Most are raised before or around execution, but one thrown from
 * inside a host callback crosses the Lua boundary like any other host
 * exception — picking up the Lua context this interface exposes on its way
 * out. Catch this to separate "I configured it wrong" from "the script
 * failed".
 */
abstract class LuaLogicException extends \LogicException implements LuaThrowable
{
    /**
     * @var list<array<string, mixed>>|null Backs getLuaTrace(); see
     * LuaException::$luaTrace.
     */
    private ?array $luaTrace = null;

    /**
     * @var \DevelopGravity\LuaExt\Sandbox|null Backs getSandbox(); see
     * LuaException::$luaSandbox.
     */
    private ?\DevelopGravity\LuaExt\Sandbox $luaSandbox = null;

    /**
     * Serialize without the sandbox — the same redaction, for the same
     * reasons, as {@see LuaException::__serialize()}: one of these thrown
     * from a host callback carries the sandbox too, and it cannot cross a
     * process boundary.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array {}

    /**
     * Restore from {@see self::__serialize()}; hostile input handled as in
     * {@see LuaException::__unserialize()}.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void {}

    /** @inheritDoc */
    public function getLuaTrace(): ?array {}

    /** @inheritDoc */
    public function getLuaTraceAsString(): string {}

    /** @inheritDoc */
    public function getSandbox(): ?\DevelopGravity\LuaExt\Sandbox {}

    /** @inheritDoc */
    public function getChunkName(): ?string {}

    /** @inheritDoc */
    public function getLuaLine(): ?int {}
}

/**
 * A script-level error a Lua script may catch with pcall.
 *
 * Throw this from a host callback to raise an error the script is expected to
 * handle; anything else you throw aborts the script.
 */
class RuntimeError extends LuaException
{
}

/**
 * A filesystem condition a script should handle, such as a missing file or an
 * exhausted quota. Scripts see the usual `nil, message` result.
 */
class VfsError extends RuntimeError
{
}

/**
 * require() could not resolve a module through preloads, search paths or the
 * module resolver.
 */
class ModuleNotFoundError extends RuntimeError
{
}

/**
 * A failure a script is not allowed to intercept.
 *
 * Re-raised through the sandbox's pcall, xpcall and coroutine.resume so no
 * script can continue past its own limits or hide a host failure.
 */
abstract class FatalError extends LuaException
{
}

/**
 * A chunk did not compile.
 */
class SyntaxError extends FatalError
{
}

/**
 * A chunk was refused for exceeding Limits::$maxSourceBytes.
 *
 * Not a SyntaxError: nothing is wrong with the chunk, it is simply larger than
 * this sandbox accepts, and the parser never sees it. That distinction is the
 * reason this class exists. It is the one refusal on the compile path with no
 * line to report, and calling it a syntax error would send whoever reads the
 * log looking for a mistake that is not there.
 *
 * Only the host-side path throws this. Lua's own load() keeps returning
 * `fail, message` for an oversized chunk, and require() keeps raising a module
 * error, because those are their own established contracts.
 */
class SourceLimitError extends FatalError
{
}

/**
 * A binary chunk could not be vouched for, so it was not loaded.
 *
 * Covers every way that can happen: a bad or missing HMAC, a malformed seal,
 * a sealed blob with no key configured to check it against, and a raw blob
 * when raw bytecode is not permitted. They are one condition from the caller's
 * side -- this is not something the sandbox is willing to execute.
 *
 * Lua's loader validates a chunk's header and stops, so an unverified blob is
 * a crash or worse rather than an error. Refusing is the only safe answer.
 */
class BytecodeIntegrityError extends FatalError
{
}

/**
 * The script reached its memory ceiling.
 */
class MemoryLimitError extends FatalError
{
}

/**
 * The script exhausted its CPU budget.
 */
class CpuLimitError extends FatalError
{
}

/**
 * The script exceeded its wall-clock deadline. Time spent waiting on host
 * callbacks counts only with Limits::$billHostTime.
 */
class WallClockLimitError extends FatalError
{
}

/**
 * The script produced more output than its budget allowed and the configured
 * overflow behaviour was OverflowBehavior::Fail.
 */
class OutputLimitError extends FatalError
{
}

/**
 * The script exceeded its live-coroutine or coroutine-nesting cap.
 */
class CoroutineLimitError extends FatalError
{
}

/**
 * The script used a feature its sandbox was not granted.
 *
 * Raised at the moment of access: touching a withheld library's global
 * (coroutine, utf8, package, debug, require) or calling a gated member of a library that is
 * always present (os.getenv, io.open, string.dump, load, warn, the gated
 * debug functions). Fatal on purpose — the message names the capability, and
 * a script is expected to be written for the capabilities its host grants
 * rather than discovering them by probing calls.
 */
class FeatureNotGrantedError extends FatalError
{
}

/**
 * The host called Sandbox::interrupt().
 */
class HostAbortError extends FatalError
{
}

/**
 * A Lua error handler failed while handling another error.
 *
 * No shipped code path reaches it from a script. The only handler installed
 * over a call is the traceback handler, and it is written not to fail: a
 * non-string error value is described rather than converted, so a __tostring
 * that raises, loops or returns the wrong type degrades to a plain
 * RuntimeError instead of failing the handler. When that handler is refused
 * for want of C stack, the status the interpreter reports (LUA_ERRERR) reaches
 * the host as a catchable RuntimeError that says so; it is not this class. The
 * class stays because the hierarchy needs a name for a handler that fails, and
 * because a future handler could be less careful. Catching it today catches
 * nothing.
 */
class ErrorHandlerError extends FatalError
{
}

/**
 * Reserved for an interpreter panic: an unrecoverable internal fault reported
 * outside any protected call.
 *
 * No shipped code path throws it. A Lua panic function may not return -- Lua
 * calls abort() the moment it does -- so the panic handler ends the request
 * instead of raising anything catchable, and this class exists so the
 * hierarchy has a name for that fault should a recoverable panic path ever
 * exist. Catching it today catches nothing.
 */
class PanicError extends FatalError
{
}

/**
 * A value could not be converted between PHP and Lua: an unsupported type, a
 * circular reference, colliding table keys, or excessive nesting.
 */
class ConversionError extends FatalError
{
}

/**
 * The configuration is contradictory or malformed.
 *
 * Raised at construction rather than on first use, so an unsatisfiable
 * combination such as debug hooks alongside a CPU limit fails immediately.
 */
class ConfigurationError extends LuaLogicException
{
}

/**
 * An operation requires a capability the sandbox was not granted.
 */
class CapabilityError extends LuaLogicException
{
}

/**
 * The sandbox has been closed.
 */
class ClosedSandboxError extends LuaLogicException
{
}

/**
 * A sandbox was used from a thread other than the one that created it.
 *
 * Only Sandbox::interrupt() is safe to call across threads.
 */
class ThreadAffinityError extends LuaLogicException
{
}
