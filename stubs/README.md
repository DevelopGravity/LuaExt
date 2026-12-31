# luaext stubs

The public API of the [luaext](https://github.com/DevelopGravity/LuaExt) PHP extension,
declared in PHP so editors and static analysers can resolve it without loading the binary.
The extension itself is installed separately, with [PIE](https://github.com/php/pie) (see its
[README](https://github.com/DevelopGravity/LuaExt#install)); this package is only for tooling.

```bash
composer require --dev developgravity/lua-ext-stubs:<version>
```

Use the version of the extension you run. The stub package carries the same version
numbers as the extension, with no `v` prefix: `0.2.0` here is the API of `luaext` `0.2.0`.
While only pre-releases exist, name one in full, for example `0.1.0-rc.3`: Composer
refuses a pre-release when you give no version, because its default minimum stability is
`stable`.

The package requires PHP 8.5 or 8.6, the same as the extension.

## Never autoload these files

**This package deliberately declares no `autoload` section, and adding one would break
every consumer that has the extension installed.** The files declare real classes, so
`require`-ing one while `luaext` is loaded is a fatal `Cannot redeclare enum
DevelopGravity\LuaExt\OutputMode`. They are for tooling to *read*, never for the runtime
to load.

The configuration below only points tools at the files; nothing in it loads them. If you
write your own tooling that loads them, run it on a PHP without the extension (`php -n`).

## Wiring it up

**PhpStorm** needs no configuration. It indexes everything under `vendor/`, so completion
and type inference work as soon as the package is installed.

**PHPStan**: list the files under `scanFiles`. PHPStan reads them without running them
and learns the classes from them, whether or not the extension is loaded.

```neon
parameters:
    scanFiles:
        - vendor/developgravity/lua-ext-stubs/luaext.stub.php
        - vendor/developgravity/lua-ext-stubs/luaext_exceptions.stub.php
```

Do not use `stubFiles` for these files. That option only refines what PHPStan already
knows about a class, taking its PHPDoc from the stub, so with the extension absent PHPStan
reports `DevelopGravity\LuaExt\Sandbox` and the other classes as unknown.

**Psalm**:

```xml
<stubs>
    <file name="vendor/developgravity/lua-ext-stubs/luaext.stub.php" />
    <file name="vendor/developgravity/lua-ext-stubs/luaext_exceptions.stub.php" />
</stubs>
```

If your `vendor` directory is elsewhere, change the paths in either configuration to match.

## What is in the package

`luaext.stub.php` (the sandbox, its configuration and result classes, the filesystem and
module interfaces) and `luaext_exceptions.stub.php` (the exception hierarchy), plus
`composer.json`, this file and the licence. The method bodies are empty; the files are
declarations and PHPDoc only.

## This repository is generated

Do not commit here. It is a `git subtree split` of `stubs/` in
[DevelopGravity/LuaExt](https://github.com/DevelopGravity/LuaExt), pushed from there by
hand after each release is published, and the split only ever fast-forwards. A commit
made directly on this side breaks that fast-forward permanently. The tag for a version
points at the split commit, not at the extension's commit of the same name.

The same two files generate the extension's C arginfo, so a signature here cannot drift
from the compiled binary. That is why this package is a split and not a hand-maintained
copy. Report anything wrong with them on the
[extension's issue tracker](https://github.com/DevelopGravity/LuaExt/issues).

## Licence

MIT, the same as the extension. See the
[LICENSE](https://github.com/DevelopGravity/LuaExt-Stubs/blob/main/LICENSE) file.
