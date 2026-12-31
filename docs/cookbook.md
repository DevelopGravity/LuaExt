# Cookbook

Recipes for building a host around `Sandbox`. They assume you have read the [configuration reference](configuration.md) and, for anything that touches the filesystem or module loading, [docs/lua-api.md](lua-api.md).

The code is checked against the stubs in `stubs/luaext.stub.php` and `stubs/luaext_exceptions.stub.php` (`tools/check-docs-api.php`), and the recipes run on a working build. Where a recipe builds a `Sandbox` without `Limits`, the default limits apply (1 s CPU, 5 s wall clock, 32 MiB). Set your own for untrusted code. `eval()`, `call()` and `takeOutput()` are `#[\NoDiscard]`: use the return value or cast the call to `(void)`.

## Exposing host services via `registerObject()`

A sandboxed script can never `dlopen` a binary LuaRocks module — that's an architectural property of the vendored, hidden-visibility Lua build, not a policy switch (see [SECURITY.md](../SECURITY.md#what-this-does-not-defend-against)). So there is no way to get, say, a real `sqlite` LuaRocks module running inside a sandbox. The supported pattern instead is: implement the capability as ordinary PHP, expose the specific methods you want reachable, and let the extension handle the boundary.

`registerObject(string $name, object $instance, ?array $methods = null)` publishes an existing object to Lua as a table of bound method callables. Selection is explicit only — either pass an allowlist of method names, or mark methods with `#[LuaMethod]` (optionally renaming what Lua sees: `#[LuaMethod('query')]`). An object with neither throws `ConfigurationError` at registration time; there's no implicit "expose everything public" mode.

**Type your parameters — the boundary enforces them strictly.** Every argument a script passes is held to your declared signature under `strict_types=1` semantics, whatever the calling file's own pragma: a Lua string never coerces into an `int` parameter, arity is exact (missing *and* surplus arguments refuse), and the script gets a catchable error naming the argument. That makes a typed signature your input validation: declare `int $id` and the method body never sees anything else. See [docs/lua-api.md](lua-api.md#arguments-are-strictly-typed-and-arity-is-exact) for the full contract.

### Example: a read-only SQLite query service

This is how you get "SQL in Lua" without a binary rock: the sandbox never touches SQLite directly, it calls back into PHP, and PHP does the actual querying against a connection the host fully controls.

```php
<?php

declare(strict_types=1);

namespace App\Lua;

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\LuaMethod;
use PDO;
use PDOException;

final class ReadOnlyQueryService
{
    public function __construct(
        private readonly PDO $readOnlyDatabaseConnection,
    ) {
    }

    /**
     * Run a single read-only SELECT statement and return every matching row.
     *
     * Defense in depth, in order: the connection itself should be opened against
     * a read-only DSN (e.g. SQLite's `sqlite:file:/path/to.db?mode=ro` URI form, or a
     * MySQL/Postgres user grant with SELECT only); the statement-prefix check
     * below is a fast, cheap rejection, not the actual security boundary; and
     * whether a driver accepts several statements in one prepare() depends on
     * the driver and its settings, so do not rely on that either.
     *
     * @param array<int, int|float|string|null> $boundParameters Positional bind values.
     * @return array<int, array<string, int|float|string|null>>
     * @throws RuntimeError When the statement isn't a SELECT, or the query fails.
     */
    #[LuaMethod('query')]
    public function runSelectQuery(string $sqlQuery, array $boundParameters = []): array
    {
        if (! preg_match('/^\s*SELECT\b/i', $sqlQuery)) {
            throw new RuntimeError('Only SELECT statements are permitted.');
        }

        try {
            $preparedStatement = $this->readOnlyDatabaseConnection->prepare($sqlQuery);
            // A Lua table {1} arrives keyed from 1; PDO wants positions from 0.
            $preparedStatement->execute(array_values($boundParameters));

            return $preparedStatement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $databaseException) {
            throw new RuntimeError(
                message: "Query failed: {$databaseException->getMessage()}",
                previous: $databaseException,
            );
        }
    }
}
```

```php
<?php

declare(strict_types=1);

use App\Lua\ReadOnlyQueryService;
use DevelopGravity\LuaExt\Sandbox;

$readOnlyConnection = new PDO('sqlite:file:/var/data/widgets.db?mode=ro');

$sandbox = new Sandbox();
$sandbox->registerObject('database', new ReadOnlyQueryService($readOnlyConnection));

[$widgetRows] = $sandbox->eval(<<<'LUA'
    return database.query("SELECT id, name FROM widgets WHERE active = ?", {1})
LUA);
```

A callback returns exactly one Lua value. Returning an array gives the script a table, not several results — `table.unpack` is how a script spreads one into many.

Note the indexing when it does. Array keys are carried across unchanged rather than renumbered, so a PHP list arrives 0-indexed and its first element sits outside what Lua counts as the sequence. A script iterating the rows above with `ipairs` would silently start at the second one; `pairs` walks all of them, and a callback that wants to hand back a Lua-idiomatic sequence should return a 1-based array (`array_combine(range(1, count($rows)), $rows)`) rather than rely on the script to know. Preserving keys is deliberate — renumbering could not survive mixed or sparse arrays, and would make the round trip lossy — but it is the sharpest edge in the conversion layer.

`RuntimeError` is the one exception type a callback should throw for a condition the script is meant to handle — a malformed query, a permission problem, anything a Lua-side `pcall` should be able to catch. The script reads its message (at most 8 KiB). Any other exception is fatal to the call: a script's `pcall` cannot catch it, the script reads only `a host callback failed`, and the caller of `eval()` or `call()` receives the original exception. See [exceptions.md](exceptions.md#what-a-script-reads-of-a-host-failure).

Through this bridge, object identity never crosses the boundary — Lua gets bound closures, never a reference to `$instance` it could otherwise introspect. Instances of a class you have NOT registered stay a `ConversionError` at every crossing. When instances genuinely should cross, that is a separate, equally explicit grant: `registerClass()` below.

## Wrapping instances with `registerClass()`

Where `registerObject()` publishes one instance's methods, `registerClass()` lets *instances themselves* cross as unforgeable userdata proxies — scripts hold many independent objects, call `#[LuaMethod]`-marked methods with the colon syntax, construct through marked statics or an exposed constructor, chain through auto-wrapped returns, and use operators mapped with `#[LuaOperator]` or the `operators:` parameter. Trust stays per-sandbox and exposure stays explicit, exactly as with `registerObject()`.

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\LuaOperator;
use DevelopGravity\LuaExt\Operator;
use DevelopGravity\LuaExt\Sandbox;

final class Duration
{
    #[LuaMethod]
    public function __construct(private int $seconds = 0) {}

    #[LuaMethod]
    public static function minutes(int $count): self
    {
        return new self($count * 60);
    }

    #[LuaMethod]
    public function seconds(): int
    {
        return $this->seconds;
    }

    #[LuaOperator(Operator::Add)]
    public function plus(self $other): self
    {
        return new self($this->seconds + $other->seconds);
    }
}

$sandbox = new Sandbox();
$sandbox->registerClass(Duration::class);

[$totalSeconds] = $sandbox->eval(<<<'LUA'
    local total = Duration.minutes(5) + Duration.new(90)
    return total:seconds()
LUA);
```

A proxy passed back to PHP unwraps to the **original instance** (`===` holds), destructors run when a host callback returns, when a Lua function that a long callback called returns to it, when the outermost call returns, or when the sandbox is destroyed, never inside Lua's collector, and `stats()->liveObjectProxies` counts what the interpreter still holds. For self-contained wrappers — a `#[LuaClass]` attribute carrying the maps plus `SandboxConfig::$classes` granting them at construction — and the three authoring caveats (nearest-ancestor matching, operator parameter types, host-side memory), see the [README's "Wrapping host objects"](../README.md#wrapping-host-objects).

Every registration — `registerLibrary()`, `registerObject()`, `registerClass()` — claims its Lua name exactly once for the sandbox's lifetime; a later registration wanting a claimed name is a `ConfigurationError`, and `unregister()` is the way back (a retired class stops wrapping new instances, while proxies a script already holds keep working).

## Implementing a `FileSystem` backend

Granting the `vfs` capability gives a script a conventional-looking `io` library backed by a `FileSystem` implementation you provide. The interface is intentionally blob-oriented — no handles, no offsets, no quota checks — because all of that lives in the C VFS layer, which enforces `VfsQuota` (open handles, per-file/total byte caps, file count, charged operation count per sandbox call, path length/depth) *before* your backend ever sees a call — the full table is in [configuration.md](configuration.md#vfsquota). That's why backend implementations stay small: a backend author never re-implements quota logic, and a backend that has no built-in limits of its own is still fully protected by the extension.

```php
<?php

declare(strict_types=1);

namespace App\Lua;

use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;

final class InMemoryFileSystem implements FileSystem
{
    /** @var array<string, string> */
    private array $fileContentsByPath = [];

    /** @var array<string, int> */
    private array $fileModifiedAtByPath = [];

    public function exists(string $path): bool
    {
        return $this->stat($path) !== null;
    }

    public function stat(string $path): ?FileStat
    {
        if (array_key_exists($path, $this->fileContentsByPath)) {
            return new FileStat(
                size: strlen($this->fileContentsByPath[$path]),
                mtime: $this->fileModifiedAtByPath[$path],
            );
        }

        // A directory exists exactly while a file lives beneath it.
        if ($this->childNamesOf($path) !== []) {
            return new FileStat(size: 0, mtime: 0, isDirectory: true);
        }

        return null;
    }

    public function read(string $path): string
    {
        return $this->fileContentsByPath[$path]
            ?? throw new VfsError("No such file: {$path}");
    }

    public function write(string $path, string $contents): void
    {
        $this->fileContentsByPath[$path] = $contents;
        $this->fileModifiedAtByPath[$path] = time();
    }

    public function delete(string $path): void
    {
        unset($this->fileContentsByPath[$path], $this->fileModifiedAtByPath[$path]);
    }

    public function rename(string $fromPath, string $toPath): void
    {
        $this->fileContentsByPath[$toPath] = $this->read($fromPath);
        $this->fileModifiedAtByPath[$toPath] = $this->fileModifiedAtByPath[$fromPath];
        unset($this->fileContentsByPath[$fromPath], $this->fileModifiedAtByPath[$fromPath]);
    }

    /**
     * Names of the direct children of a directory, not paths: "b.txt", never "/a/b.txt".
     *
     * @return list<string>
     */
    public function list(string $directoryPath): array
    {
        return $this->childNamesOf($directoryPath);
    }

    /** @return list<string> */
    private function childNamesOf(string $directoryPath): array
    {
        $directoryPrefix = rtrim($directoryPath, '/') . '/';
        $childNames = [];

        foreach (array_keys($this->fileContentsByPath) as $path) {
            if (str_starts_with($path, $directoryPrefix)) {
                $childNames[explode('/', substr($path, strlen($directoryPrefix)), 2)[0]] = true;
            }
        }

        return array_map('strval', array_keys($childNames));
    }
}
```

`list()` returns the **names** of a directory's direct children (`b.txt`, not `/a/b.txt`), and `stat()` reports a directory with `isDirectory: true`. The extension walks the tree with these two to count files against `VfsQuota::$maxFiles`, so return names. Paths below the listed directory (`/a/b.txt` or `sub/b.txt`) are counted too, each with a `stat()` and never walked; a single trailing `/` (`sub/`) names the directory `sub`; an absolute path elsewhere, or one with an empty, `.` or `..` component, counts as one file without a `stat()`. A listing that names a directory and also the paths below it counts those files twice, so a quota holds earlier than the files alone would make it. The backends here keep a flat path-to-contents map, so a directory exists while a file lives beneath it.

Throwing `VfsError` (a `RuntimeError` subclass) for a missing file keeps the failure script-catchable: the script gets the conventional `nil, message`. Any other `RuntimeError` of this extension is treated the same way. Any other exception is fatal, on the theory that a storage-layer exception (a dropped connection, say) is a host problem, not something a script should be expected to `pcall` around.

For the files a script leaves open, which are written when the call ends, this decides whether you hear of a failure: a `VfsError` or another `RuntimeError` of this extension is dropped, and anything else is thrown by `eval()` or `call()` after every file was tried. See [exceptions.md](exceptions.md#files-left-open-at-the-end-of-a-call).

A Redis-backed variant follows the same shape; the interesting difference is that isolating tenants is entirely the backend's responsibility — the VFS layer only canonicalizes paths within whatever namespace a backend chooses to expose, it has no concept of "which customer" on its own:

```php
<?php

declare(strict_types=1);

namespace App\Lua;

use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use Redis;

final class RedisFileSystem implements FileSystem
{
    private readonly string $contentHashKey;

    private readonly string $modifiedAtHashKey;

    public function __construct(
        private readonly Redis $redisConnection,
        private readonly string $tenantKeyPrefix,
    ) {
        $this->contentHashKey = "{$this->tenantKeyPrefix}:content";
        $this->modifiedAtHashKey = "{$this->tenantKeyPrefix}:mtime";
    }

    public function exists(string $path): bool
    {
        return $this->stat($path) !== null;
    }

    public function stat(string $path): ?FileStat
    {
        $contents = $this->redisConnection->hGet($this->contentHashKey, $path);

        if ($contents !== false) {
            $modifiedAtUnixTimestamp = (int) $this->redisConnection->hGet($this->modifiedAtHashKey, $path);

            return new FileStat(size: strlen($contents), mtime: $modifiedAtUnixTimestamp);
        }

        // A directory exists exactly while a file lives beneath it.
        if ($this->list($path) !== []) {
            return new FileStat(size: 0, mtime: 0, isDirectory: true);
        }

        return null;
    }

    public function read(string $path): string
    {
        $contents = $this->redisConnection->hGet($this->contentHashKey, $path);

        return $contents !== false ? $contents : throw new VfsError("No such file: {$path}");
    }

    public function write(string $path, string $contents): void
    {
        $this->redisConnection->hSet($this->contentHashKey, $path, $contents);
        $this->redisConnection->hSet($this->modifiedAtHashKey, $path, (string) time());
    }

    public function delete(string $path): void
    {
        $this->redisConnection->hDel($this->contentHashKey, $path);
        $this->redisConnection->hDel($this->modifiedAtHashKey, $path);
    }

    public function rename(string $fromPath, string $toPath): void
    {
        $this->write($toPath, $this->read($fromPath));
        $this->delete($fromPath);
    }

    /**
     * Names of the direct children of a directory, not paths: "b.txt", never "/a/b.txt".
     *
     * @return list<string>
     */
    public function list(string $directoryPath): array
    {
        $directoryPrefix = rtrim($directoryPath, '/') . '/';
        $childNames = [];

        foreach (array_keys($this->redisConnection->hGetAll($this->contentHashKey) ?: []) as $path) {
            if (str_starts_with((string) $path, $directoryPrefix)) {
                $childNames[explode('/', substr((string) $path, strlen($directoryPrefix)), 2)[0]] = true;
            }
        }

        return array_map('strval', array_keys($childNames));
    }
}
```

`$tenantKeyPrefix` — a pair of Redis hashes per tenant, one for content and one for modification times — is what keeps one host's sandboxes from ever seeing another's files; construct a fresh `RedisFileSystem` per tenant rather than sharing one across sandboxes with different owners.

A backend that can seek may implement `RangedFileSystem extends FileSystem` (`readRange`, `writeRange`, `truncate`) instead. The extension then reads and writes ranges rather than holding the whole file in the handle, which spares `VfsQuota::$maxTotalBytes` and the memory limit, and a write reaches the backend when the script makes it rather than at close. It does not raise `VfsQuota::$maxFileBytes`: every range must end within that limit, so a file larger than it cannot be read past that offset. It also costs one backend call per read or write instead of one per file. Use it for files too large to buffer comfortably, not by default; the [performance notes](performance.md#filesystem-backend-shape) have the figures.

## Vendoring pure-Lua libraries

Pure-Lua libraries — including pure-Lua LuaRocks packages like `dkjson`, `penlight`, or `inspect` — run inside the sandbox just fine, under the same limits as the rest of the script, because they're nothing but ordinary Lua source. The recommended way to serve them is a small `ModuleResolver` that reads straight from a vendored directory you commit into your own repository — this needs only the `require` capability, not `vfs`/`vfsWrite`, since the library code isn't part of the sandbox's own virtual filesystem at all:

```php
<?php

declare(strict_types=1);

namespace App\Lua;

use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;

final readonly class VendoredLuaLibraryResolver implements ModuleResolver
{
    public function __construct(
        private string $vendorDirectoryPath,
    ) {
    }

    public function resolve(string $moduleName, string $requestedByChunkName): ?ModuleSource
    {
        $relativeSourcePath = str_replace('.', '/', $moduleName) . '.lua';
        $absoluteSourcePath = "{$this->vendorDirectoryPath}/{$relativeSourcePath}";

        if (! is_file($absoluteSourcePath)) {
            return null;
        }

        return new ModuleSource(
            code: file_get_contents($absoluteSourcePath),
            chunkName: "=vendor/{$moduleName}",
            isBytecode: false,
        );
    }
}
```

```php
<?php

declare(strict_types=1);

use App\Lua\VendoredLuaLibraryResolver;
use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(
    capabilities: (new Capabilities())->with(require: true),
    moduleResolver: new VendoredLuaLibraryResolver(__DIR__ . '/../vendor-lua'),
));

[$encodedJson] = $sandbox->eval('return require("dkjson").encode({hello = "world"})');
```

The extension accepts only module names of letters, digits, `_`, `.` and `-` (128 bytes at most) and refuses the rest before `resolve()` runs, so the name this resolver turns into a path cannot contain a separator or a `..` segment. A resolver that builds paths from other input has to do that check itself.

To vendor a rock: extract its `.lua` sources (LuaRocks packages are ordinary source trees; no LuaRocks or C toolchain is needed to just copy the files out) into `vendor-lua/`, matching the module name a script would `require()`. Because resolution falls back through `preload` → VFS `modulePaths` → your `ModuleResolver` in that order (see [docs/lua-api.md](lua-api.md#require-semantics)), you can also serve vendored libraries from the VFS itself under `SandboxConfig::modulePaths` (default `['/?.lua', '/?/init.lua']`) if you'd rather keep library code alongside user-authored VFS content — that route does need `vfs` granted, since it's the same virtual filesystem user scripts see.

Binary (C) LuaRocks are not an option under either approach — see [SECURITY.md](../SECURITY.md#what-this-does-not-defend-against) for why that's architectural rather than a missing resolver feature.

## Capturing or streaming output

`SandboxConfig::outputMode` controls what happens to `print`/`io.write`/`io.stderr` output. `OutputMode::Discard` is cheapest when a script's output doesn't matter to you at all.

Buffered capture, retrieved after the call:

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(outputMode: OutputMode::Buffer));

// eval() is #[\NoDiscard]; cast to (void) when its multi-return array isn't needed.
(void) $sandbox->eval('print("hello from lua")');

$capturedOutput = $sandbox->takeOutput();
```

`getOutput()` reads without clearing; `takeOutput()` reads and clears in one step — useful when a sandbox handles several `call()`s and you want per-call output rather than an ever-growing buffer. `stats()->outputTruncated` tells you whether any emitted output was lost — for either budget (`Limits::$outputBytes` or `Limits::$memoryBytes`), in either overflow mode, or because the output callback threw while a write was waiting behind a channel switch.

> **In `OutputMode::Buffer`, `Limits::$outputBytes` bounds what is buffered at once, not what a script may produce in total.** `takeOutput()` hands over the bytes *and* the budget they occupied, so a host draining in a loop gives the script room to print again. `stats()->outputTruncated` does not reset: a host that took a truncated buffer still needs to know it was incomplete.
>
> A host that calls `takeOutput()` in a loop around `call()` therefore places no ceiling on a script's *cumulative* output. Memory stays bounded, and the CPU and wall-clock limits still apply. If you need a total cap, count the bytes you drain.
>
> **In `OutputMode::Callback` and `OutputMode::Discard` it is a total for the sandbox's life**, and `takeOutput()` gives nothing back. For a long-lived streaming sandbox, size `outputBytes` for its whole life, or set it to `0` and count the bytes in the callback.

Streaming, for a script whose output should reach a client incrementally rather than all at once at the end:

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(
    outputMode: OutputMode::Callback,
    outputCallback: static function (string $outputChunk, bool $isStandardError): void {
        // Flush immediately — e.g. onto an open SSE or WebSocket connection.
        // $isStandardError distinguishes io.stderr writes from print()/io.stdout ones.
        fwrite($isStandardError ? STDERR : STDOUT, $outputChunk);
        flush();
    },
    outputChunkBytes: 4096,
));

(void) $sandbox->eval('function run() print("first line") io.write("second line\n") end');

// call() is #[\NoDiscard]; cast to (void) when its multi-return array isn't needed.
(void) $sandbox->call('run');
```

Callback chunks flush at whichever comes first: the `outputChunkBytes` threshold, a newline, a channel change (`print` to `io.stderr`), `getOutput()`/`takeOutput()`, or `close()`. A `call()`/`eval()` returning is deliberately not a flush point, so a trailing partial line stays buffered across calls until one of those events delivers it.

- A flush that a limit stopped mid-script leaves the rest owed, in order. The next of those events delivers it in pieces of at most `outputChunkBytes`. The one exception is `close()` (and destruction, and request shutdown) when PHP is too short of memory to copy the next piece: it then hands the whole remainder over in one larger piece rather than lose it.
- A callback that throws while the rest is delivered at `close()` ends the delivery: the exception reaches the caller and what was still owed is dropped.
- A sandbox destroyed rather than closed while a host exception is unwinding still delivers the output it owes. The exception is set aside while the callback runs and is what the caller catches afterwards. If the callback throws as well, the caller catches the callback's exception, with the exception that was unwinding as its `getPrevious()`.
- If the callback calls `exit()`, the request ends as `exit()` asks. A sandbox destroyed by `exit()` itself delivers nothing.
- If `Limits::outputOverflow` is `OverflowBehavior::Fail` (the default) instead of `Truncate`, exceeding `outputBytes` raises an *uncatchable* `OutputLimitError`: a script cannot wrap its own `print` calls in `pcall` to buy itself unlimited output.

## Recording per-script resource usage

`Sandbox::stats(): SandboxStats` returns a readonly, `JsonSerializable` snapshot intended specifically for logging and billing pipelines — it's meant to be handed straight to a metrics client rather than picked apart field by field. It is callable from inside a PHP callback while a script runs, after a call completes, and at any time until `close()`; after `close()` it throws `ClosedSandboxError`.

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

final class MeteredLuaRunner
{
    private const float PRICE_PER_CPU_SECOND_IN_USD = 0.00002;

    public function __construct(
        private readonly MetricsClient $metricsClient,
    ) {
    }

    /** @return list<mixed> */
    public function runScript(Sandbox $sandbox, string $scriptEntryPoint): array
    {
        $returnValues = $sandbox->call($scriptEntryPoint);

        $usageSnapshot = $sandbox->stats();

        // SandboxStats is JsonSerializable, so it can be logged or billed without
        // hand-mapping fields.
        $this->metricsClient->record('lua.sandbox.usage', $usageSnapshot);

        return $returnValues;
    }

    /** Billing on CPU time consumed is a multiplication once you have the snapshot. */
    public function costInUsd(Sandbox $sandbox): float
    {
        return $sandbox->stats()->cpuSeconds * self::PRICE_PER_CPU_SECOND_IN_USD;
    }
}
```

`MetricsClient` and `PRICE_PER_CPU_SECOND_IN_USD` belong to your application. The fields of the snapshot are listed in [Usage statistics](configuration.md#usage-statistics).

Because `stats()` stays readable until `close()`, a long-running or multi-call sandbox can be sampled progressively (e.g. from an output callback) for near-real-time metering rather than only a single end-of-run total.

## Validating a script before you store it

A host that lets people author Lua wants to reject a broken script when it is **saved**,
not when it next runs — and to show the author which line to fix. `validate()` answers
that as data rather than by throwing, so it fits an ordinary form-validation path:

```php
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(maxSourceBytes: 64 * 1024)));

$result = $sandbox->validate($submittedSource, '@user-rule-' . $ruleId . '.lua');

if (!$result->valid) {
    return back()->withErrors([
        'source' => sprintf('Line %d: %s', $result->line ?? 0, $result->message),
    ]);
}
```

**Give the chunk name a `@` or `=` prefix.** Lua reads the first character of a chunk name
as a mode flag, and that choice decides whether you get a line number back:

| Chunk name | Lua displays it as | `line` / `chunkName` |
|---|---|---|
| `'@rule-42.lua'` | `rule-42.lua` | reported |
| `'=(load)'` | `(load)` | reported |
| `'rule-42.lua'` | `rule-42.lua` | reported — **normalised to `@rule-42.lua`** |

An unprefixed name would be *source text* to Lua, quoted as `[string "..."]`, leaving no
name to match against its message and therefore no line to report. **`validate()` normalises
it**, because reporting a position is the method's whole purpose.

That normalisation is `validate()`-only, and deliberately so: `compile()` and `eval()` are
thin wrappers over Lua's loader and keep its convention, so `compile($src, 'rule.lua')` still
reports `[string "rule.lua"]` and a null chunk name. Passing a prefix explicitly keeps every
method in agreement.

Three things make it fit that job rather than `compile()` in a `try`/`catch`:

- **Nothing runs.** The chunk is parsed and discarded. A script whose top level would
  delete something cannot do so by being validated.
- **The sandbox's limits apply**, because it is an instance method. `maxSourceBytes` above
  refuses an oversized submission before the parser sees it — and reports `valid: false`
  with a `line` of `null`, since a size refusal has no position in the file. The CPU and
  wall-clock limits bound the parse too: a breach throws `CpuLimitError`,
  `WallClockLimitError` or `HostAbortError` rather than returning `valid: false`, and a reused sandbox whose
  lifetime budget is already spent refuses to validate at all.
- **Only a parse failure is data.** A closed sandbox, a cross-thread call or a limit breach
  still throws: those say something went wrong on the *host*, and reporting them as "your Lua is
  invalid" would send the author looking at code that is fine.

`ValidationResult` is `JsonSerializable`, so it can go straight back to a form or an API:

```php
echo json_encode($sandbox->validate('return ((', '@draft.lua'));
// {"valid":false,"message":"draft.lua:1: unexpected symbol near <eof>","line":1,"chunkName":"draft.lua"}
```

Validating does not guarantee the script will *succeed* — it only guarantees it parses.
Runtime failures, and every resource limit, still apply when it actually runs.

## Not paying to compile the same script twice

`eval()` parses its source on every call. On a 3.5 KB script that is ~79 µs per call, so a
loop or a long-lived worker pays for the same parse over and over. There are two ways out,
and which applies depends entirely on whether your sandbox outlives the work.

### If the sandbox is long-lived: turn the cache on

```php
$sandbox = new Sandbox(new SandboxConfig(
    limits: new Limits(maxCachedChunks: 64),   // the default
    cacheCompiledChunks: true,
));
```

Measured **5.6×** on that 3.5 KB script (84.3 µs → 15.0 µs). Cached chunks are billed
against `memoryBytes` and counted by `stats()->cachedChunks`, and past `maxCachedChunks`
evaluation keeps working and simply stops caching — a full cache never turns a working
call into a failing one.

**It does nothing for a sandbox built per request.** That shape starts with an empty
cache every time, so it pays the parse anyway and the retention is pure cost. The setting
is off by default for exactly this reason: it is a win for one usage shape and a waste in
the other, and only you know which you have.

### If the sandbox is per-request: cache sealed bytecode

`compile()` + `dump()` produces a binary chunk that `compileBinary()` loads far faster
than parsing, and the gap widens as scripts grow:

| Script | Parse | Sealed (checksum) | Sealed (HMAC) |
|---|---:|---:|---:|
| 3.8 KB | 87 µs | **11 µs** (7.6×) | 33 µs (2.6×) |
| 200 KB | 4348 µs | **488 µs** (8.9×) | 1602 µs (2.7×) |

Bytecode is dangerous to load, so everything `dump()` produces is sealed and
`compileBinary()` verifies it first. The default seal is an unkeyed **xxh128 checksum**:
no key to manage, no INI to open, and 25 µs on a 297 KB blob. Only blobs from *elsewhere*
— `string.dump()` output, a build step — need `luaext.allow_raw_bytecode=1`.

```php
$cache = new SealedBytecodeCache();   // no key needed: SealMode::Checksum is the default
```

Switch to `SealMode::Authenticated` when the store might be reachable by another process:
it seals with HMAC-SHA256 over a key you supply, so a blob sealed under one key will not
load under another and accidental sharing fails closed instead of working. It costs about
48× the checksum (1219 µs against 25 µs on 297 KB), which is still ahead of a 4.4 ms
parse.

```php
use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class SealedBytecodeCache
{
    /** @var array<string, string> */
    private array $compiled = [];

    /** A sandbox that runs scripts: it may load sealed bytecode and cannot dump any. */
    public function sandbox(): Sandbox
    {
        // Default SealMode::Checksum: no key, and dump() still seals.
        return new Sandbox(new SandboxConfig(
            capabilities: (new Capabilities())->with(loadBytecode: true),
        ));
    }

    public function bytecodeFor(string $source, string $chunkName): string
    {
        $cacheKey = hash('xxh128', $chunkName . "\0" . $source);

        if (!isset($this->compiled[$cacheKey])) {
            // Compiles and dumps only; it never runs a script.
            $builder = new Sandbox(new SandboxConfig(
                capabilities: (new Capabilities())->with(dumpBytecode: true),
            ));

            try {
                $this->compiled[$cacheKey] = $builder->compile($source, $chunkName)->dump(true);
            } finally {
                $builder->close();
            }
        }

        return $this->compiled[$cacheKey];
    }
}
```

Every request then builds a sandbox from `sandbox()`, calls
`compileBinary($cache->bytecodeFor(...))`, and pays a verification instead of a parse.
`compileBinary()` needs the `loadBytecode` capability and `dump()` needs `dumpBytecode`;
the recipe grants each only to the sandbox that uses it.

**What the seal is protecting you from.** Lua's loader validates a binary chunk's header
and stops — not its opcodes, register indices or jump targets. Flipping one byte at each
position of a chunk and loading each:

| Outcome | Unsealed, 150 B | Unsealed, 297 KB | Sealed, either |
|---|---:|---:|---:|
| Refused cleanly | 57% | 17% | **100%** |
| Ran, right answer anyway | 23% | 82% ran | 0% |
| **Ran, WRONG answer** | 8% | — | 0% |
| Killed the process | 13% | 2% | 0% |

**It gets worse as scripts get bigger.** The loader validates the header and little else, so
the checked fraction shrinks as the blob grows: on a 297 KB chunk only 17% of single-byte
corruptions were refused and 82% loaded and ran (whether those answers were right was not
recorded). A silent wrong answer is worse than a crash, because nothing tells you.

A crafted chunk is worse again than a corrupted one: it is arbitrary native code in your
PHP workers.

**Where the key must and must not go.** Keep it in process memory — `random_bytes(32)` at
startup — and give the same key to the sandbox that dumps and the one that loads
(this replaces the two `new SandboxConfig(...)` calls in the class above):

```php
use DevelopGravity\LuaExt\SealMode;

$bytecodeKey = random_bytes(32);   // at least 16 bytes

$dumpConfig = new SandboxConfig(
    capabilities: (new Capabilities())->with(dumpBytecode: true),
    sealMode: SealMode::Authenticated,
    bytecodeKey: $bytecodeKey,
);
$loadConfig = new SandboxConfig(
    capabilities: (new Capabilities())->with(loadBytecode: true),
    sealMode: SealMode::Authenticated,
    bytecodeKey: $bytecodeKey,
);
```

A blob sealed under one key will not load under another, so a shared
store stops being a way in: whatever an attacker writes there will not verify. That
property is the reason to seal rather than to be careful.

It does **not** survive host compromise. An attacker who can read your process memory has
the key, and a host that caches the key beside the bytecode has authenticated nothing.

**If you genuinely need raw, unsealed bytecode** — loading blobs from a build step, say —
an operator must set `luaext.allow_raw_bytecode=1` in `php.ini`. It is `PHP_INI_SYSTEM`,
so no application code can turn it on, and `phpinfo()` reports whether it is open. Prefer
sealing: it is the same speed and none of the exposure.

## Running Lua from a queued job

A `Sandbox` wraps a live `lua_State` — a C heap outside PHP's allocator, pinned to the
thread that made it — so it cannot be serialized, exactly as a PDO connection or a curl
handle cannot. Queue the **configuration**, and build the sandbox on the worker.

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\Exception\LuaThrowable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RunUserScript implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $source,
        private readonly SandboxConfig $config,
    ) {}

    public function handle(): void
    {
        // Built here, never carried in the payload.
        $sandbox = new Sandbox($this->config);

        try {
            [$result] = $sandbox->eval($this->source, '@user-script.lua');

            // ... persist $result ...
        } catch (LuaThrowable $error) {
            // Survives the boundary: message, code, and the Lua traceback are all
            // intact if this exception is itself serialized by the failed-job
            // machinery. getSandbox() is null on the far side, deliberately.
            report($error);

            throw $error;
        } finally {
            $sandbox->close();
        }
    }
}

RunUserScript::dispatch(
    'return 6 * 7',
    new SandboxConfig(limits: new Limits(cpuSeconds: 2.0, memoryBytes: 16 * 1024 * 1024)),
);
```

`Limits`, `Capabilities`, `VfsQuota` and `SandboxConfig` are plain readonly value objects
and serialize normally — pinned by `tests/01-basic/config-objects-survive-a-queue.phpt` so
it stays that way.

**The one thing that cannot travel is an output callback.** `SandboxConfig::$outputCallback`
is typed `?\Closure`, and PHP refuses to serialize closures. `laravel/serializable-closure`
does not help, because a `SerializableClosure` is not a `Closure` and will not satisfy the
type. Queue the config without a callback and attach the behaviour worker-side — use
`OutputMode::Buffer` and read `takeOutput()` after the call, which is the shape that
survives a queue anyway.

**In-process deferred work is unaffected.** `defer()`, `terminating()` and
`register_shutdown_function` all run in the same process and serialize nothing, so a live
sandbox is still there. Only a real queue worker crosses a process boundary.

## Closing a sandbox

`close()` releases the interpreter and everything a script left in it. Dropping the last reference to a `Sandbox` does the same, except in three cases a long-lived process (a queue worker, FrankenPHP's worker mode, RoadRunner, Swoole) should plan for:

- **A callback that can reach the sandbox keeps it alive.** A closure with `use ($sandbox)`, an arrow function that reads `$sandbox`, and a method of an object that holds the sandbox each make a reference cycle through the interpreter, and PHP's cycle collector cannot see that part of it. Such a sandbox, with its Lua heap, lives until the end of the request unless you call `close()`. Do so in a `finally` block.
- **A PHP fatal error inside a call leaves the Lua heap allocated.** After an `E_USER_ERROR` or a `max_execution_time` stop in a host callback, the interpreter's frames are gone and it cannot be closed safely, so its memory is kept until the *process* ends. Exceptions, `exit()` and PHP's `memory_limit` are not affected. Restart workers after a number of requests (`pm.max_requests` in FPM), or set [`luaext.use_zend_mm`](configuration.md#ini-settings), which makes the Lua heap request memory.
- **A sandbox can stay full.** When a script leaves finalisers waiting that need more memory than the sandbox has left, every later call ends in `MemoryLimitError`. If a sandbox you reuse still refuses after one more call, close it and build a new one.

```php
$sandbox = new Sandbox();

try {
    $sandbox->registerLibrary('host', ['closed' => fn (): bool => $sandbox->isClosed()]);
    [$closed] = $sandbox->eval('return host.closed()');
} finally {
    $sandbox->close();
}
```

## Coroutine patterns

Coroutines fit naturally into the strictly call-scoped model as long as they're used for in-script control flow that starts and finishes within one `call()`/`eval()` — generators, iterators, small cooperative schedulers. What they cannot do is survive past that call, or suspend across a PHP callback.

A generator/iterator, entirely conventional Lua:

```lua
local function fibonacciSequence(count)
    return coroutine.wrap(function()
        local previous, current = 0, 1
        for _ = 1, count do
            coroutine.yield(current)
            previous, current = current, previous + current
        end
    end)
end

for value in fibonacciSequence(10) do
    print(value)
end
```

An in-script cooperative scheduler — several coroutines taking turns within a single call, still fully synchronous from PHP's perspective:

```lua
local function makeWorker(workerName, stepCount)
    return coroutine.create(function()
        for step = 1, stepCount do
            print(workerName .. " step " .. step)
            coroutine.yield()
        end
    end)
end

local workers = {makeWorker("A", 3), makeWorker("B", 2)}

while #workers > 0 do
    for index = #workers, 1, -1 do
        local worker = workers[index]
        coroutine.resume(worker)
        if coroutine.status(worker) == "dead" then
            table.remove(workers, index)
        end
    end
end
```

**Nothing here continues after `call()` returns.** Every coroutine created during a call — however deep the nesting, whatever its status — is force-closed the moment the outermost `call()`/`eval()` returns, success, error, or timeout alike (see [docs/lua-api.md](lua-api.md#coroutines)). If a script stashes a coroutine in a global, that reference is a dead thread by the next call; resuming it raises Lua's ordinary "cannot resume dead coroutine" error, not a resurrection of old state.

That also means there is no way to hand a live coroutine to PHP and resume it later — a coroutine value crossing the boundary is a `ConversionError`, by design; there is no PHP-side handle to await, poll, or resume out of band. Anything that actually needs to run in the background — a job queue, a long poll, work that spans multiple requests — belongs to PHP-native async tooling (amphp, ReactPHP, Fibers) sitting *outside* the sandbox, which calls `Sandbox::call()` synchronously for each discrete unit of work it needs Lua to do. Trying to model background work as a coroutine a script squirrels away for later does not work, and isn't a bug to work around — it's the guarantee that a sandbox holds zero execution state once control returns to PHP.

**A sandbox with a call suspended in a Fiber is busy.** A host callback may call `Fiber::suspend()` — an async host awaiting I/O inside a callback does — and the call stays open, frames and all, until its Fiber resumes and the callback returns. Until then the sandbox refuses every call from any other Fiber (and from the main program) with a `ConfigurationError`. That includes a Fiber the callback itself starts and calls the sandbox from: the sandbox cannot know that Fiber will not suspend half-way. A nested `eval()` from the callback, in the same Fiber, is fine. Use one sandbox per Fiber (or per task), or finish a call before another task needs the sandbox. PHP runs a destructor that its cycle collector frees in a Fiber of its own when the collection happens inside a Fiber, so such a destructor cannot use a busy sandbox either: it gets the same exception, even though the host started no Fiber, and the suspended call resumes normally afterwards. `interrupt()`, `isClosed()`, `stats()` and `limits()` answer from any Fiber while the sandbox is busy.
