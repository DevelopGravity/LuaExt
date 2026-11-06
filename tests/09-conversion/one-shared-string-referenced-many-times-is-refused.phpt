--TEST--
One 1 MiB string referenced 1500 times is refused instead of copied 1500 times
--EXTENSIONS--
luaext
--INI--
memory_limit=256M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The Lua heap holds the string once, but the converter makes a PHP copy per
// reference, which is 1500 MiB here. Charged per visit against memoryBytes, the
// third copy does not fit.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$script = 'local s = string.rep("x", 1024 * 1024) local t = {} for i = 1, 1500 do t[i] = s end return t';

memory_reset_peak_usage();
$before = memory_get_usage();

try {
	(void) $sandbox->eval($script, '=shared');
	echo "NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "refused: ", $error::class, "\n";
}

printf("peak growth under 16 MiB: %s\n", var_export(memory_get_peak_usage() - $before < 16 * 1024 * 1024, true));

// The same string spread over separate return values shares one budget.
try {
	(void) $sandbox->eval('local s = string.rep("x", 1024 * 1024) return s, s, s, s', '=multi');
	echo "NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "multi-return refused: ", $error::class, "\n";
}

// And what fits still comes back.
[$one] = $sandbox->eval('return string.rep("y", 1024 * 1024)', '=fits');
printf("fits: %d bytes\n", strlen($one));

?>
--EXPECT--
refused: DevelopGravity\LuaExt\Exception\MemoryLimitError
peak growth under 16 MiB: true
multi-return refused: DevelopGravity\LuaExt\Exception\MemoryLimitError
fits: 1048576 bytes
