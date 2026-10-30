--TEST--
Element order does not change how large a string a result can carry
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

// The converter pays for small items in advance blocks. When a large item does
// not fit a whole block, the unspent part of the block already held must count
// toward it, or putting a small element first would shrink what can be returned.

function converts(string $mode, string $shape, int $length): bool
{
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
	$script = sprintf('local s = string.rep("x", %d) ' . $shape, $length);

	try {
		if ($mode === 'eval') {
			(void) $sandbox->eval($script, '=probe');
		} else {
			(void) $sandbox->eval($script, '=probe');
			(void) $sandbox->getGlobal('g');
		}

		return true;
	} catch (MemoryLimitError) {
		return false;
	}
}

function largest(string $mode, string $shape): int
{
	$low = 1024;
	$high = 4 * 1024 * 1024;

	while ($high - $low > 64) {
		$middle = intdiv($low + $high, 2);

		if (converts($mode, $shape, $middle)) {
			$low = $middle;
		} else {
			$high = $middle;
		}
	}

	return $low;
}

// getGlobal converts the table as the root of the walk, so the order effect
// shows on the parent. eval opens a reserve for the outer array first, so it is
// compared against the bare string, which carries no such reserve.
$getLast = largest('getGlobal', 'g = {s, "a"}');
$getFirst = largest('getGlobal', 'g = {"a", s}');
$getBare = largest('getGlobal', 'g = s');
$evalFirst = largest('eval', 'local t = {"a", s} return t');
$evalLast = largest('eval', 'local t = {s, "a"} return t');

printf("getGlobal order difference under 1 KiB: %s\n", var_export(abs($getLast - $getFirst) < 1024, true));
printf("getGlobal element within 1 KiB of the bare string: %s\n", var_export(abs($getFirst - $getBare) < 1024, true));
printf("eval order difference under 1 KiB: %s\n", var_export(abs($evalLast - $evalFirst) < 1024, true));
printf("eval element within 1 KiB of the bare string: %s\n", var_export(abs($evalFirst - $getBare) < 1024, true));

// A function handle store that cannot grow the registry is a budget refusal.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));

try {
	(void) $sandbox->eval('local f = function() end local t = {} for i = 1, 100000 do t[i] = f end return t', '=handles');
	echo "NOT REFUSED\n";
} catch (MemoryLimitError) {
	echo "handles: MemoryLimitError\n";
}

?>
--EXPECT--
getGlobal order difference under 1 KiB: true
getGlobal element within 1 KiB of the bare string: true
eval order difference under 1 KiB: true
eval element within 1 KiB of the bare string: true
handles: MemoryLimitError
