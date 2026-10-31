--TEST--
Nested trace arguments of kept host exceptions are charged at every depth
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The callback's array argument is pinned by the exception trace. A 1 MiB
// string wrapped in nested tables must be charged like a flat one, or 300 kept
// errors pin hundreds of MB of PHP memory under a 4 MiB sandbox.

foreach (['flat' => 's', 'nested' => '{{s}}', 'deep' => '{{{{{{s}}}}}}'] as $shape => $argument) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
	$sandbox->registerLibrary('host', [
		'failarr' => static function (mixed $payload): never {
			throw new RuntimeError('rejected');
		},
	]);

	memory_reset_peak_usage();
	$before = memory_get_usage();
	$outcome = 'completed';

	try {
		(void) $sandbox->eval(
			'local s = string.rep("x", 1048576) local kept = {} '
			. 'for i = 1, 300 do local ok, err = pcall(host.failarr, ' . $argument . ') kept[i] = err end '
			. 'return #kept',
			'=nested'
		);
	} catch (MemoryLimitError) {
		$outcome = 'refused';
	}

	printf("%s: refused, peak growth under 64 MiB: %s\n", $shape, $outcome,
		var_export(memory_get_peak_usage() - $before < 64 * 1024 * 1024, true));
}

?>
--EXPECT--
flat: refused, peak growth under 64 MiB: true
nested: refused, peak growth under 64 MiB: true
deep: refused, peak growth under 64 MiB: true
