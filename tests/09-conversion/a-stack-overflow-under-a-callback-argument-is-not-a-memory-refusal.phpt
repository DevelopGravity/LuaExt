--TEST--
A callback argument refused for the interpreter's own stack ceiling is a ConversionError, never a MemoryLimitError
--EXTENSIONS--
luaext
--INI--
memory_limit=256M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConversionError;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The ledger is nowhere near its ceiling, so a refused stack growth here can
// only be the interpreter's own stack-size limit. The frame the conversion runs
// in is shallow while the whole stack is nearly full, so the height of the
// current frame must not be taken for the stack's.

$conversionErrors = 0;
$memoryErrors = 0;

// Frames short of the deepest recursion; the band where the conversion itself
// meets the ceiling is a few dozen frames wide.
foreach ([15, 25, 35, 45] as $padding) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 256 * 1024 * 1024, cpuSeconds: 30.0, wallClockSeconds: 60.0)));
	$sandbox->registerLibrary('host', ['f' => static fn (array $value): int => 1]);

	$script = <<<LUA
local nested = {} local c = nested for i = 1, 50 do c[1] = {} c = c[1] end
local maxdepth = 0
local function measure(n) maxdepth = n return 1 + measure(n + 1) end
pcall(measure, 0)
local target = maxdepth - $padding
local function descend(n) if n >= target then return host.f(nested) end return 1 + descend(n + 1) end
local ok, err = pcall(descend, 0)
return ok
LUA;

	try {
		(void) $sandbox->eval($script, '=deep');
	} catch (ConversionError) {
		$conversionErrors++;
	} catch (MemoryLimitError) {
		$memoryErrors++;
	}
}

printf("never a MemoryLimitError: %s\n", var_export($memoryErrors === 0, true));
printf("the overflow is seen as a ConversionError: %s\n", var_export($conversionErrors > 0, true));

?>
--EXPECT--
never a MemoryLimitError: true
the overflow is seen as a ConversionError: true
