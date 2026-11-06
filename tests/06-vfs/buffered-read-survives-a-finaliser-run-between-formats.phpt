--TEST--
A finaliser that closes a buffered file between two read formats cannot crash the next format
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// Each format pushes a long Lua string, which may run a collection, and a
// collection runs script finalisers in the middle of the multi-format read.
// One that closes the file releases its buffer, so every format re-checks the
// handle before it touches the buffer, and a closed handle raises a catchable
// error rather than slicing NULL.
final class TwoHundredLines implements FileSystem
{
	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return str_repeat(str_repeat('x', 100) . "\n", 200); }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	/** @return list<string> */
	public function list(string $path): array { return []; }
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: new TwoHundredLines(),
	limits: new Limits(memoryBytes: 64 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
	vfsQuota: new VfsQuota(maxOperations: 0, maxFiles: 0),
));

$closedErrors = $sandbox->eval(<<<'LUA'
	local closedErrors = 0
	for round = 1, 3000 do
		local file = io.open("/a", "r")
		setmetatable({}, {__gc = function() pcall(file.close, file) end})
		for i = 1, 100000 do
			if not pcall(file.seek, file, "set", 0) or not pcall(file.read, file, 60, "l", "l", "l", "l", "l", "l", "l") then
				closedErrors = closedErrors + 1
				break
			end
		end
		pcall(file.close, file)
	end
	for round = 1, 3000 do
		local file = io.open("/a", "r")
		setmetatable({}, {__gc = function() pcall(file.close, file) end})
		for i = 1, 100000 do
			local ok = pcall(function()
				file:seek("set", 0)
				for first in file:lines(60, "l", "l", "l", "l", "l", "l") do end
			end)
			if not ok then
				closedErrors = closedErrors + 1
				break
			end
		end
		pcall(file.close, file)
	end
	return closedErrors
LUA);

echo $closedErrors === [6000] ? "every round ended in a closed-file error\n" : "unexpected: " . json_encode($closedErrors) . "\n";
$sandbox->close();
echo "survived\n";
?>
--EXPECT--
every round ended in a closed-file error
survived
