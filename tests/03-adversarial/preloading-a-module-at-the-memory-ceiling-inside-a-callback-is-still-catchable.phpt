--TEST--
Preloading a module with a full heap from a host callback runs the callback's catch and finally, and close() works
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(require: true),
	limits: new Limits(memoryBytes: 2 * 1024 * 1024),
));

$loader = $sandbox->eval('return function() end')[0];

$sandbox->registerLibrary('host', [
	'preload' => function () use ($sandbox, $loader): void {
		try {
			for ($i = 0; $i < 3000; $i++) {
				$sandbox->preloadModule('m' . str_repeat('a', 100) . $i, $loader);
			}

			echo "no refusal\n";
		} catch (MemoryLimitError) {
			echo "callback caught MemoryLimitError\n";
		} finally {
			echo "callback finally\n";
		}
	},
]);

try {
	(void) $sandbox->eval(<<<'LUA'
K = {}
local n = 0
while collectgarbage("count") * 1024 < 2 * 1024 * 1024 - 3000 do
  n = n + 1
  K[n] = string.rep("k", 40) .. n
end
host.preload()
LUA, '=outer');
	echo "script finished\n";
} catch (Throwable $error) {
	echo 'host caught ', get_class($error), "\n";
}

$sandbox->close();
echo "closed\n";
?>
--EXPECT--
callback caught MemoryLimitError
callback finally
script finished
closed
