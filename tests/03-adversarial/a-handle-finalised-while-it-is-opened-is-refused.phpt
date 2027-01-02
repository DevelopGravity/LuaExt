--TEST--
A file handle finalised by the script while the backend reads it is refused, and nothing is written to a released handle
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// The backend's read() runs while the handle is being built, and from there a
// script with debugMutate can reach the handle through the registry's handle
// table and run its finaliser. The open must notice, give back what the read
// returned and refuse, instead of storing the contents in a handle that no
// longer owns anything.
final class ReentrantFileSystem implements FileSystem
{
	use MemoryFileSystemBody {
		read as private innerRead;
	}

	public ?Closure $hook = null;

	public function read(string $path): string
	{
		if ($this->hook !== null) {
			($this->hook)();
		}

		return str_repeat('f', 100000) . $path;
	}
}

$filesystem = new ReentrantFileSystem();
$filesystem->files['/f'] = 'x';
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(debugMutate: true, vfs: true, vfsWrite: true),
	limits: new Limits(memoryBytes: 32 << 20, cpuSeconds: 30.0),
	filesystem: $filesystem,
	vfsQuota: new VfsQuota(maxTotalBytes: 1 << 30, maxOperations: 1000000),
));

$finalise = $sandbox->eval(<<<'LUA'
	local registry = debug.getregistry()
	local file = io.open("/f")
	local file_metatable = debug.getmetatable(file)
	file:close()
	local finaliser = file_metatable.__gc
	return function()
		for key, handles in next, registry do
			if type(key) == "userdata" and type(handles) == "table" then
				for handle in next, handles do
					if type(handle) == "userdata" and debug.getmetatable(handle) == file_metatable then
						finaliser(handle)
					end
				end
			end
		end
	end
	LUA)[0];

$filesystem->hook = static function () use ($finalise): void {
	(void) $finalise->call();
};

$baseline = memory_get_usage();
$last = null;

for ($round = 0; $round < 100; $round++) {
	$last = $sandbox->eval('local file, message = io.open("/f") return tostring(file), tostring(message)');
}

printf("last open: %s | %s\n", $last[0], $last[1]);
printf("sandbox memory under 1 MiB: %s\n", var_export($sandbox->stats()->memoryBytes < 1 << 20, true));

$filesystem->hook = null;
unset($finalise, $last);
$sandbox->close();
gc_collect_cycles();
printf("php memory after close under 256 KiB: %s\n", var_export(memory_get_usage() - $baseline < 256 * 1024, true));

?>
--EXPECT--
last open: nil | the file was closed while it was being opened
sandbox memory under 1 MiB: true
php memory after close under 256 KiB: true
