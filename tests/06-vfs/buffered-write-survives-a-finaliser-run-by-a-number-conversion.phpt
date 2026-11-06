--TEST--
A finaliser run while a buffered write converts a number argument cannot close the handle under it
--EXTENSIONS--
luaext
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

// Turning a number into a string allocates a Lua string and may run a
// collection, and a collection runs script finalisers in the middle of
// file:write. One that closes the file releases its buffer, so the buffered
// write must judge the handle after the conversion, not before it, or it
// splices into NULL.
final class EmptyFileSystem implements FileSystem
{
	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	/** @return list<string> */
	public function list(string $path): array { return []; }
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new EmptyFileSystem(),
	limits: new Limits(memoryBytes: 64 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
	vfsQuota: new VfsQuota(maxOperations: 0, maxFiles: 0),
));

$closedErrors = $sandbox->eval(<<<'LUA'
	local closedErrors = 0
	for round = 1, 3000 do
		local file = io.open("/a", "a")
		setmetatable({}, {__gc = function() pcall(file.close, file) end})
		for i = 1, 100000 do
			if not pcall(file.write, file, i + 0.5) then
				closedErrors = closedErrors + 1
				break
			end
		end
	end
	return closedErrors
LUA);

echo $closedErrors === [3000] ? "every round ended in a closed-file error\n" : "unexpected: " . json_encode($closedErrors) . "\n";
$sandbox->close();
echo "survived\n";
?>
--EXPECT--
every round ended in a closed-file error
survived
