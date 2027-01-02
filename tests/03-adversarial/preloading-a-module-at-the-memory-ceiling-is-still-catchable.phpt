--TEST--
Preloading a module with a full heap throws a catchable MemoryLimitError and the request continues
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

// Leave the heap a few KiB under the ceiling, then keep preloading: every
// call pushes the module name into Lua, so one of them meets the refusal.
(void) $sandbox->eval(<<<'LUA'
K = {}
local n = 0
while collectgarbage("count") * 1024 < 2 * 1024 * 1024 - 3000 do
  n = n + 1
  K[n] = string.rep("k", 40) .. n
end
LUA, '=fill');

try {
	for ($i = 0; $i < 3000; $i++) {
		$sandbox->preloadModule('m' . str_repeat('a', 100) . $i, $loader);
	}

	echo "no refusal\n";
} catch (MemoryLimitError) {
	echo "caught MemoryLimitError\n";
}

$sandbox->close();
echo "host continues\n";
?>
--EXPECT--
caught MemoryLimitError
host continues
