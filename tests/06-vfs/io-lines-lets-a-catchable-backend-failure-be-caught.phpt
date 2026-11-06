--TEST--
io.lines hands a catchable backend exception to pcall, as io.open does
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class CatchableOutage extends RuntimeError
{
}

final class OutageFileSystem implements FileSystem
{
	public function exists(string $path): bool { throw new CatchableOutage('store is read-locked'); }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

// docs/exceptions.md promises that a RuntimeError from the backend is catchable
// inside Lua. io.open and io.lines both keep that promise: each lets the
// backend's pending exception reach the pcall boundary, rather than raising its
// own error over it, which would make the boundary refuse to swallow it.
foreach (['io.open', 'io.lines'] as $function) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true),
		filesystem: new OutageFileSystem(),
	));

	try {
		$result = $sandbox->eval("local ok, message = pcall($function, '/x') return tostring(ok), tostring(message)");
		printf("%s: script saw %s\n", $function, json_encode($result));
	} catch (Throwable $caught) {
		printf("%s: host saw %s: %s\n", $function, $caught::class, $caught->getMessage());
	}
}
?>
--EXPECT--
io.open: script saw ["false","store is read-locked"]
io.lines: script saw ["false","store is read-locked"]
