# LuaExt

[![CI](https://github.com/DevelopGravity/LuaExt/actions/workflows/ci.yml/badge.svg?branch=develop)](https://github.com/DevelopGravity/LuaExt/actions/workflows/ci.yml)
[![Lint](https://github.com/DevelopGravity/LuaExt/actions/workflows/lint.yml/badge.svg?branch=develop)](https://github.com/DevelopGravity/LuaExt/actions/workflows/lint.yml)
[![Packagist](https://img.shields.io/packagist/v/developgravity/lua-ext?include_prereleases&label=packagist)](https://packagist.org/packages/developgravity/lua-ext)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A PHP extension that embeds a vendored, patched **Lua 5.5.1** interpreter to run **untrusted, user-supplied Lua code** safely: portable CPU/wall-clock/memory limits enforced inside the interpreter itself, and capability-based trust configuration.

Package: `developgravity/lua-ext` · extension name `luaext` · namespace `DevelopGravity\LuaExt` · license MIT · PHP 8.5 and 8.6.

> **Status: a young package — please report anything you hit.** Every capability the extension defines is implemented, and the `.phpt` suite covers compilation, the PHP↔Lua boundary, the CPU/wall-clock/memory/output budgets, the capability-gated standard library, coroutines, the virtual filesystem, `require()`, the profiler, Lua language conformance, and the adversarial cases where a script tries to catch its own limit breach.
>
> What it has not had is age: no external security audit, and not yet the variety of real workloads that shakes out the last defects in an extension like this. If something misbehaves — a wrong answer, a crash, a limit that did not hold — [open an issue](https://github.com/DevelopGravity/LuaExt/issues). For anything that looks like a sandbox escape, please use the private channel in [SECURITY.md](SECURITY.md) instead.

## Requirements

- PHP **8.5** or **8.6** (NTS and ZTS). The build refuses anything older, and `composer.json` allows nothing newer until it has been tested. ZTS builds compile and pass the suite, but behaviour under *real* concurrency — several worker threads running sandboxes at once, as FrankenPHP and friends do — has no test coverage yet; see [what SECURITY.md does not defend against](SECURITY.md#what-this-does-not-defend-against) before caching sandboxes across worker threads.
- **Linux** (x64, arm64) or **macOS** (x64, arm64): a C toolchain to build from source. No system Lua is used or required.
- **Windows** x64: builds, and installs as a prebuilt DLL with no toolchain needed. See [platform support](docs/platform-support.md) for what "enforced" means per OS and for the current state of Windows test coverage.

## Install

Via [PIE](https://github.com/php/pie):

```bash
pie install developgravity/lua-ext:0.1.0-rc.4
```

**The version suffix is required**, and while the releases are still release candidates it has to name one explicitly — a bare `pie install developgravity/lua-ext` looks for a stable version and finds none. Linux and macOS build from source; Windows x64 installs the prebuilt DLL attached to that release. Building from a checkout works too: `phpize && ./configure && make && make install`. The configure options `--enable-luaext-debug` and `--enable-luaext-sanitize=<list>` are for development; see [CONTRIBUTING.md](CONTRIBUTING.md).

`dev-develop` tracks the branch tip and is there for trying unreleased work — **pin a commit (`dev-develop#<sha>`) if you deploy it**, or you will silently move with the branch.

For IDE autocomplete and static analysis without loading the extension, add the stub package as a dev dependency. Name a version, for the same reason as above:

```bash
composer require --dev developgravity/lua-ext-stubs:0.1.0-rc.4
```

Its files declare real classes, so they are never autoloaded. Tools read them: PHPStan needs them under `scanFiles` (not `stubFiles`), Psalm under `<stubs>`, PhpStorm needs nothing. [stubs/README.md](stubs/README.md) has the configuration.

## Quick start

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

$sandbox = new Sandbox();

$sandbox->registerLibrary('host', [
    'greet' => fn (string $name): string => "Hello, {$name}!",
]);

[$greeting] = $sandbox->eval('return host.greet("World")');

$doublerChunk = $sandbox->compile('return function(value) return value * 2 end', chunkName: 'double.lua');
[$doubleFunction] = $doublerChunk->call();
[$doubled] = $doubleFunction->call(21);

$sandbox->close();
```

Exposing an existing object uses `registerObject()` with the `#[LuaMethod]` attribute — only methods explicitly marked (or explicitly allowlisted) become callable from Lua:

```php
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;

final class TextService
{
    #[LuaMethod]
    public function upper(string $inputText): string
    {
        return strtoupper($inputText);
    }
}

$sandbox = new Sandbox();
$sandbox->registerObject('text', new TextService());

[$shouted] = $sandbox->eval('return text.upper("hi there")');
```

### Wrapping host objects

When instances themselves should cross, `registerClass()` turns them into unforgeable userdata proxies: scripts hold many independent objects, call marked methods with Lua's colon syntax, construct through marked statics or `.new`, chain fluently, and use mapped operators — with no Lua-side glue at all. A `#[LuaClass]` attribute carries the configuration on a wrapper class you author (PHP attributes cannot attach to inherited methods, which is exactly what the class-level maps are for), and `SandboxConfig::$classes` grants it at construction, written once for every sandbox built from that config:

```php
<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use DevelopGravity\LuaExt\LuaClass;
use DevelopGravity\LuaExt\LuaOperator;
use DevelopGravity\LuaExt\Operator;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

#[LuaClass(
    luaName: 'Carbon',
    methods: ['parse', 'now', 'copy', 'addDays', 'format'],
    operators: ['lessThan' => Operator::LessThan],
)]
final class LuaCarbon extends CarbonImmutable
{
    // New methods may carry attributes — only inherited ones cannot.
    #[LuaOperator(Operator::Add)]
    public function plus(self $other): static
    {
        return $this->addRealUnit('second', $other->getTimestamp());
    }

    // Carbon's own addDays() is a magic method, which cannot be exposed; a real one can.
    public function addDays(int $days): static
    {
        return $this->addUnit('day', $days);
    }
}

$config = new SandboxConfig(classes: [LuaCarbon::class]);
$sandbox = new Sandbox($config); // the Carbon table is ready, nothing else to call
```

```lua
local launch = Carbon.parse("2026-09-07 12:00:00")
local freeze = launch:copy():addDays(-14)
print(launch:addDays(10):format("Y-m-d"))
print(freeze < launch)
```

Three things wrapper authors should know. **Subclass matching walks the instance's own parent chain**, so a plain vendor instance made elsewhere in host code is not an instance of your wrapper and will not wrap under its registration — construct the wrapper class at the boundary, or register the vendor class directly with the array parameters. **Operator validation checks arity, never parameter types** — map methods that genuinely accept the registered instance. And **the wrapped objects' memory is host memory**: it is deliberately not charged to `Limits::$memoryBytes` (PHP's own `memory_limit` is the bound, since object allocation goes through ZendMM), with `stats()->liveObjectProxies` as the observability hook for a script hoarding instances.

**`new Sandbox()` with no arguments is the untrusted baseline** — every capability closed except coroutines, `os.time`, `debug.traceback` and `utf8`, and every limit at its default. There is no separate "safe mode" flag to forget. Object identity never crosses the boundary uninvited: `registerObject()` hands Lua bound method callables, and only classes explicitly registered with `registerClass()` cross as proxies — unforgeable userdata whose reachable surface is exactly the methods you marked.

## Why this exists

[`LuaSandbox`](https://www.mediawiki.org/wiki/LuaSandbox) has run untrusted, user-submitted Lua for Wikipedia's Scribunto modules since 2012. LuaExt builds on the ideas it proved: the sandbox belongs inside the interpreter rather than around it, limits have to be enforced where instructions execute, and a host assembles the standard library it wants instead of subtracting from the one it got.

LuaExt is a separate extension and not a contribution to LuaSandbox because the changes do not fit that project's mandate, which is MediaWiki. Moving from Lua 5.1 to 5.5 changes the language under every Scribunto module, and a virtual filesystem hands a capability to an environment that deliberately has none. LuaSandbox is developed on [Wikimedia Gerrit](https://gerrit.wikimedia.org/r/admin/repos/mediawiki/php/luasandbox); its GitHub repository is a read-only mirror. LuaExt is MIT-licensed and developed on GitHub.

What that bought:

1. **Limits that are enforced on every platform, or say they aren't.** `LuaSandbox`'s `setCPULimit()` is built on Linux-only POSIX timers; on macOS and Windows it compiles to a stub, so the call succeeds and the limit is never enforced. LuaExt enforces CPU and wall-clock budgets on all three platforms, and `Sandbox::features()` reports the real per-platform enforcement level and clock resolution, so a host is never silently unprotected. See [platform support](docs/platform-support.md).
2. **A current Lua, vendored and patched in-tree.** `LuaSandbox` targets Lua 5.1. LuaExt vendors and patches **Lua 5.5.1** and never uses the system `liblua`. The sandboxing checks live in the interpreter's hot loops, which is why they cost [0% to +5.4% rather than +80%](docs/performance.md).
3. **Coroutines and a filesystem.** `LuaSandbox` removed coroutines because its timeout hook could not span them. LuaExt exposes them by default, capped and strictly call-scoped; the interrupt follows whichever coroutine is running. It also adds a host-implemented virtual filesystem: every path is canonicalised and every quota enforced before a backend is called.

This is a from-scratch rewrite, not a fork, and there is no compatibility shim. See [migrating from LuaSandbox](docs/migrating-from-luasandbox.md).

## Versioning

[Semantic versioning](https://semver.org/), with plain tags and no `v` prefix (`1.2.0`, not `v1.2.0`).

The promise that matters for a sandbox is what a *non-major* upgrade is allowed to do, so it is worth stating precisely:

- **Patch and minor releases never change behaviour you already depend on.** No renamed or removed class, method, parameter or enum case; no parameter changing type or meaning; no default value changing; no exception class changing to a different one for the same condition; and nothing that was allowed becoming refused.
- **Minor releases may add.** New capabilities, limits, config fields, statistics and exception subclasses arrive in minor versions, always defaulting to the previous behaviour. A new `Capabilities` flag defaults closed; a new `Limits` field defaults to what the previous version effectively did.
- **Anything that tightens the sandbox is a major release**, even when the tightening is a bug fix. If a script could reach something it should not have, closing that hole changes what previously-working scripts can do — so it waits for a major and is called out in [CHANGELOG.md](CHANGELOG.md).

Two things are deliberately outside the guarantee, because pinning them would freeze the sandbox rather than the API:

- **The vendored Lua version.** A Lua patch release can arrive in a minor; a new Lua *minor* (5.5 → 5.6) is a major, since it changes the language user scripts are written in.
- **A security fix with no compatible form.** If the only way to close a sandbox escape is to break something, it ships in a patch and says so loudly. That is the one exception, and the trade is the reason the project exists.

Anything the API does that this file, [docs/configuration.md](docs/configuration.md) or the stubs do not describe is unspecified, not promised — internal struct layouts, message wording, `SandboxStats` field *values*, and the order of anything not documented as ordered.

## Documentation

**Using it**

- [docs/configuration.md](docs/configuration.md) — `Capabilities`, `Limits`, `VfsQuota`: every field, its default, and what it bounds.
- [docs/cookbook.md](docs/cookbook.md) — practical recipes: host services (including a PDO/SQLite example), `FileSystem` backends, vendoring pure-Lua libraries, output capture, usage-based billing, coroutine patterns.
- [docs/lua-api.md](docs/lua-api.md) — the Lua-side reference: exactly which standard library members are available, replaced or absent, plus `require()` and coroutine semantics.
- [docs/exceptions.md](docs/exceptions.md) — the exception hierarchy, what a script can and cannot catch, and how to read a Lua traceback.
- [docs/playground.md](docs/playground.md) — a browser playground in one file under `examples/`: every capability, limit and quota behind a Run button, with an in-memory VFS and live stats.

**Choosing how to run it**

- [docs/platform-support.md](docs/platform-support.md) — per-platform CPU-clock precision and what `features()` reports.
- [docs/performance.md](docs/performance.md) — what the sandbox costs, measured: the interpreter against stock Lua, and a matrix across the compile cache, output modes, filesystem backend shapes and the profiler.
- [docs/migrating-from-luasandbox.md](docs/migrating-from-luasandbox.md) — the mechanical rename, and the behaviour changes that are not mechanical.

**Working on it**

- [CONTRIBUTING.md](CONTRIBUTING.md) — how to build (including the debug PHP that is the only thing able to see a leak), what every gate checks, where a new test belongs, and the C conventions that keep untrusted code contained.

**Trusting it**

- [SECURITY.md](SECURITY.md) — the threat model: what is and is not defended against, the trust model, and how to report a vulnerability.
- [CHANGELOG.md](CHANGELOG.md) — release notes.

## License

MIT. See [LICENSE](LICENSE). The vendored Lua interpreter under `third_party/lua-5.5.1/` keeps its own upstream MIT license file — Lua is Copyright © Lua.org, PUC-Rio, distributed under the same MIT terms as this project.
