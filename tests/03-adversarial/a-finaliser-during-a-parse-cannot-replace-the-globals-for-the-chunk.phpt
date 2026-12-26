--TEST--
A finaliser that replaces the globals slot while a chunk is parsed makes the load refuse, for eval, compile and require
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A parse of a large chunk allocates enough for the collector to run, and the
// finalisers of garbage the script left behind run with it (each one puts
// itself back, so every cycle runs them again): one replaces the globals slot.
// Whatever the load does with the slot has to happen at the point of use: the
// chunk is refused (a RuntimeError for the host, a caught error for the script)
// and never loaded with a value that is not a table as its _ENV. Only that
// refusal counts: a chunk that loads and then fails on a bad _ENV does not.
// Afterwards the slot is put back and the sandbox works.
$big = "x = 1\n" . str_repeat("x = {1, 2, 3, 'xxxxxxxx'}\n", 30000);

foreach (['eval', 'compile', 'require'] as $mode) {
	$refused = 0;

	for ($round = 0; $round < 4; $round++) {
		$filesystem = new MemoryFileSystem();
		$filesystem->files['/big.lua'] = $big;
		$sandbox = new Sandbox(new SandboxConfig(
			capabilities: new Capabilities(debugMutate: true, gcControl: true, require: true, vfs: true),
			limits: new Limits(cpuSeconds: 30.0),
			filesystem: $filesystem,
		));

		$restore = $sandbox->eval(<<<'LUA'
			local registry = debug.getregistry()
			local globals = registry[2]
			local armed = false
			function arm() armed = true end
			local metatable
			metatable = {__gc = function(object)
				if armed then registry[2] = 5 end
				setmetatable(object, metatable)
			end}
			for i = 1, 300 do setmetatable({}, metatable) end
			return function() registry[2] = globals end
			LUA)[0];
		(void) $sandbox->eval('arm() return 1');
		(void) $sandbox->eval('return 2');

		try {
			switch ($mode) {
				case 'eval':
					(void) $sandbox->eval($big);
					break;
				case 'compile':
					(void) $sandbox->compile($big);
					break;
				case 'require':
					(void) $sandbox->eval('local ok, message = pcall(require, "big") if not ok then error(message, 0) end');
					break;
			}
		} catch (Throwable $thrown) {
			if (str_contains($thrown->getMessage(), 'the globals slot holds no table')) {
				$refused++;
			} else {
				printf("%s: %s\n", $mode, $thrown->getMessage());
			}
		}

		(void) $restore->call();
		$answer = $sandbox->eval('return 1 + 1')[0];

		if ($answer !== 2) {
			echo "the sandbox does not work afterwards\n";
		}

		$sandbox->close();
	}

	printf("%s: refused %s of 4\n", $mode, $refused > 0 ? 'some' : 'none');
}

echo "survived\n";

?>
--EXPECT--
eval: refused some of 4
compile: refused some of 4
require: refused some of 4
survived
