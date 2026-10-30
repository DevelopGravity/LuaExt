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

function converts(string $script, int $length): bool
{
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));

	try {
		(void) $sandbox->eval(sprintf($script, $length), '=probe');

		return true;
	} catch (MemoryLimitError) {
		return false;
	}
}

$stringLast = 'local s = string.rep("x", %d) return {s, "a"}';
$stringFirst = 'local s = string.rep("x", %d) return {"a", s}';

$low = 1024;
$high = 4 * 1024 * 1024;

while ($high - $low > 256) {
	$middle = intdiv($low + $high, 2);

	if (converts($stringLast, $middle)) {
		$low = $middle;
	} else {
		$high = $middle;
	}
}

printf("string-first order within 1 KiB of the other: %s\n", var_export(converts($stringFirst, $low - 1024), true));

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
string-first order within 1 KiB of the other: true
handles: MemoryLimitError
