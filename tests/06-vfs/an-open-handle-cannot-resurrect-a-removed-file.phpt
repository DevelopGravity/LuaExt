--TEST--
A handle opened before os.remove or os.rename cannot write its file back into existence
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// A handle opened "w" on an existing file is not charged, so on close it must not
// write its buffer back to the old path. Were it to, removing (or renaming) the
// file in between would leave a file the count had already given back on every
// iteration, and maxFiles would be a limit nothing enforced.
function resurrect(string $class, string $variant): void
{
	$backend = new $class();
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: 3),
	));

	$script = <<<LUA
		local variant = "$variant"
		local refused = 0
		for i = 1, 20 do
			local name = "/f" .. i
			local first = assert(io.open(name, "w"))
			first:write("x")
			first:close()

			local handle = assert(io.open(name, "w"))

			if variant == "remove" then
				assert(os.remove(name))
			else
				assert(os.rename(name, name .. "g"))
				assert(os.remove(name .. "g"))
			end

			local wrote, why = handle:write("y")
			local closed, closeWhy = handle:close()

			if (wrote == nil and tostring(why):find("removed or renamed"))
				or (closed == nil and tostring(closeWhy):find("removed or renamed")) then
				refused = refused + 1
			end
		end
		return refused
		LUA;

	try {
		$result = $sandbox->eval($script, '=resurrect');
		echo $class, ' ', $variant, ' refused: ', $result[0], "\n";
	} catch (Throwable $exception) {
		echo $class, ' ', $variant, ': ', $exception::class, ': ', $exception->getMessage(), "\n";
	}

	echo $class, ' ', $variant, ' files left: ', count($backend->files), "\n";
}

foreach ([MemoryFileSystem::class, RangedMemoryFileSystem::class] as $class) {
	foreach (['remove', 'rename'] as $variant) {
		resurrect($class, $variant);
	}
}
?>
--EXPECT--
MemoryFileSystem remove refused: 20
MemoryFileSystem remove files left: 0
MemoryFileSystem rename refused: 20
MemoryFileSystem rename files left: 0
RangedMemoryFileSystem remove refused: 20
RangedMemoryFileSystem remove files left: 0
RangedMemoryFileSystem rename refused: 20
RangedMemoryFileSystem rename files left: 0
