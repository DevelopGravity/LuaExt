--TEST--
A catchable error raised after a path was canonicalised leaves no charge on the memory ledger
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// The charged path box is released before a catchable raise, so the ledger is
// not left holding it. Only the box's own finaliser would otherwise return its
// charge, and an emergency collection never runs that finaliser: without the
// explicit release, each refused call keeps about 7.7 KB on the ledger until a
// full collection. The collector is stopped here so only that explicit release
// can return the charge; the ledger may grow by the Lua heap (a few hundred
// bytes a call), never by the path box. (A refused require also builds a chunk
// name and an error text of path size in the Lua heap, so its allowance is
// wider.)
$segment = str_repeat('a', 150);
$directory = '/' . implode('/', array_fill(0, 40, $segment));

function run(string $name, string $script, array $files, ?int $stringLimit = null): void
{
	global $directory;

	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true, require: true, gcControl: true),
		filesystem: new MemoryFileSystem($files),
		modulePaths: [$directory . '/?.lua'],
		limits: new Limits(memoryBytes: 2 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null, maxStringLength: $stringLimit ?? 0),
		vfsQuota: new VfsQuota(maxOperations: 0, maxPathLength: 8000, maxPathDepth: 64),
	));

	$sandbox->registerLibrary('h', ['bytes' => static fn (): int => $sandbox->stats()->memoryBytes]);

	try {
		echo $name, ': ', var_export($sandbox->eval('local directory = "' . $directory . '"' . "\n" . $script)[0], true), "\n";
	} catch (Throwable $thrown) {
		echo $name, ': ', get_class($thrown), ' ', $thrown->getMessage(), "\n";
	}

	$sandbox->close();
}

run('rename', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(os.rename, path, "/../x") then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA, []);

run('rename-bad-type', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(os.rename, path, {}) then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA, []);

run('open', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(io.open, path, "zz") then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA, []);

run('require-syntax', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(require, "m") then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 1300000 and " flat" or " grew " .. growth)
LUA, [$directory . '/m.lua' => 'this is ( not lua']);

run('require-too-long', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(require, "m") then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA, [$directory . '/m.lua' => 'return ' . str_repeat('1', 9000)], 8500);

// io.lines checks its format count before the path box is charged, so a refused
// format count leaves no charge behind.
run('lines-too-many-formats', <<<'LUA'
	collectgarbage("stop")
	local path = directory .. "/a"
	local formats = {}
	for i = 1, 300 do formats[i] = "l" end
	local before = h.bytes()
	local refused = 0
	for i = 1, 100 do
		if not pcall(io.lines, path, table.unpack(formats)) then refused = refused + 1 end
	end
	local growth = h.bytes() - before
	return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA, [$directory . '/a' => 'x']);

// A backend that throws RuntimeError is catchable by the script, and raised
// past the wrapper that releases the path boxes. The error value retains the
// host exception and is billed for it, trace arguments included, until the
// script's garbage is collected; zend.exception_ignore_args keeps the path out
// of that retained cost so only a leaked path box can push the ledger over the
// bound (about 1 KB a call of retained exception remains, a path box is 7.7 KB).
final class ThrowingFileSystem implements FileSystem
{
	public function read(string $path): string { return ''; }

	public function write(string $path, string $contents): void {}

	/** @return list<string> */
	public function list(string $path): array { return []; }

	public function exists(string $path): bool
	{
		throw new DevelopGravity\LuaExt\Exception\RuntimeError('backend down');
	}

	public function stat(string $path): ?FileStat
	{
		throw new DevelopGravity\LuaExt\Exception\RuntimeError('backend down');
	}

	public function delete(string $path): void
	{
		throw new DevelopGravity\LuaExt\Exception\RuntimeError('backend down');
	}

	public function rename(string $from, string $to): void
	{
		throw new DevelopGravity\LuaExt\Exception\RuntimeError('backend down');
	}
}

foreach (['open' => 'io.open(path, "r")', 'remove' => 'os.remove(path)', 'rename' => 'os.rename(path, other)'] as $name => $call) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true, gcControl: true),
		filesystem: new ThrowingFileSystem(),
		limits: new Limits(memoryBytes: 2 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
		vfsQuota: new VfsQuota(maxOperations: 0, maxPathLength: 8000, maxPathDepth: 64),
	));
	$sandbox->registerLibrary('h', ['bytes' => static fn (): int => $sandbox->stats()->memoryBytes]);
	echo 'backend-throws-', $name, ': ', var_export($sandbox->eval('local directory = "' . $directory . '"' . "\n" . <<<LUA
		collectgarbage("stop")
		local path = directory .. "/a"
		local other = directory .. "/b"
		local before = h.bytes()
		for i = 1, 100 do pcall(function() return $call end) end
		local growth = h.bytes() - before
		return growth < 100 * 2000 and "flat" or "grew " .. growth
LUA)[0], true), "\n";
	$sandbox->close();
}

// io.lines opened its file after canonicalising the path, so the sweep refusal
// ("files cannot be opened while the call that owns them is closing") skipped
// the release. The backend's write() re-enters the sandbox during the call-end
// sweep and runs the loop there.
final class ReentrantFileSystem implements FileSystem
{
	public ?Sandbox $sandbox = null;
	public bool $armed = false;

	public function exists(string $path): bool { return false; }

	public function stat(string $path): ?FileStat { return null; }

	public function read(string $path): string { return ''; }

	public function delete(string $path): void {}

	public function rename(string $from, string $to): void {}

	/** @return list<string> */
	public function list(string $path): array { return []; }

	public function write(string $path, string $contents): void
	{

		if ($this->armed && $this->sandbox !== null) {
			$this->armed = false;
			echo 'lines-during-sweep: ', var_export($this->sandbox->eval(<<<'LUA'
				collectgarbage("stop")
				local segment = ("a"):rep(150)
				local parts = {}
				for i = 1, 40 do parts[i] = segment end
				local path = "/" .. table.concat(parts, "/")
				local before = h.bytes()
				local refused = 0
				for i = 1, 100 do
					if not pcall(io.lines, path) then refused = refused + 1 end
				end
				local growth = h.bytes() - before
				return refused .. (growth < 100 * 2000 and " flat" or " grew " .. growth)
LUA)[0], true), "\n";
		}
	}
}

$reentrantFileSystem = new ReentrantFileSystem();
$reentrantSandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true, gcControl: true),
	filesystem: $reentrantFileSystem,
	limits: new Limits(memoryBytes: 4 * 1024 * 1024),
	vfsQuota: new VfsQuota(maxOperations: 0, maxPathLength: 8000, maxPathDepth: 64),
));
$reentrantSandbox->registerLibrary('h', ['bytes' => static fn (): int => $reentrantSandbox->stats()->memoryBytes]);
$reentrantFileSystem->sandbox = $reentrantSandbox;
$reentrantFileSystem->armed = true;
(void) $reentrantSandbox->eval('local file = io.open("/x", "w") file:write("hi")');
$reentrantSandbox->close();
?>
--EXPECT--
rename: '100 flat'
rename-bad-type: '100 flat'
open: '100 flat'
require-syntax: '100 flat'
require-too-long: '100 flat'
lines-too-many-formats: '100 flat'
backend-throws-open: 'flat'
backend-throws-remove: 'flat'
backend-throws-rename: 'flat'
lines-during-sweep: '100 flat'
