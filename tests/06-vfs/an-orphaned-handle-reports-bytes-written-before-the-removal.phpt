--TEST--
Bytes written before os.remove or os.rename are reported lost by flush and close, never dropped silently
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

foreach ([MemoryFileSystem::class, RangedMemoryFileSystem::class] as $class) {
	foreach (['remove', 'rename'] as $variant) {
		foreach (['flush', 'close'] as $finish) {
			$backend = new $class();
			$sandbox = new Sandbox(new SandboxConfig(
				capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
				filesystem: $backend,
			));

			$script = <<<LUA
				assert(io.open("/a", "w")):close()
				local handle = assert(io.open("/a", "a"))
				handle:write("important")
				if "$variant" == "remove" then
					assert(os.remove("/a"))
				else
					assert(os.rename("/a", "/b"))
				end
				local result, message = handle:$finish()
				return result == nil and tostring(message) or "closed without error"
				LUA;

			try {
				$result = $sandbox->eval($script, '=orphan');
				echo $class, ' ', $variant, ' ', $finish, ': ', $result[0], "\n";
			} catch (Throwable $exception) {
				echo $class, ' ', $variant, ' ', $finish, ': ', $exception::class, ': ', $exception->getMessage(), "\n";
			}
		}
	}
}
?>
--EXPECT--
MemoryFileSystem remove flush: the file was removed or renamed while it was open
MemoryFileSystem remove close: the file was removed or renamed while it was open
MemoryFileSystem rename flush: the file was removed or renamed while it was open
MemoryFileSystem rename close: the file was removed or renamed while it was open
RangedMemoryFileSystem remove flush: closed without error
RangedMemoryFileSystem remove close: closed without error
RangedMemoryFileSystem rename flush: closed without error
RangedMemoryFileSystem rename close: closed without error
