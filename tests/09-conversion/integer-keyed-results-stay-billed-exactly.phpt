--TEST--
The integer-key fast path in result conversion still bills growth, conversion to a hash and a string key
--EXTENSIONS--
luaext
--INI--
memory_limit=256M
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

function attempt(string $label, string $script, int $budget): void
{
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $budget)));

	memory_reset_peak_usage();
	$before = memory_get_usage();

	try {
		$result = $sandbox->eval($script, '=' . $label);
		echo "$label: converted ", count($result[0]), "\n";
		unset($result);
	} catch (MemoryLimitError $error) {
		// The refusal must be the converter's own, not the Lua allocator's.
		printf("$label: refused by the converter: %s\n",
			var_export(str_contains($error->getMessage(), 'Converting'), true));
	}

	printf("$label: peak growth within the budget: %s\n",
		var_export(memory_get_peak_usage() - $before <= $budget, true));
}

const MIB = 1024 * 1024;

// Growth of a packed array: the slots the fast path skips are still paid for
// by the insert that doubles the table. The Lua side fits in 5 MiB, the host
// copy does not.
attempt('list', 'local t = {} for i = 1, 200000 do t[i] = i end return t', 64 * MIB);
attempt('list-refused', 'local t = {} for i = 1, 200000 do t[i] = i end return t', 5 * MIB);

// Lua rehashes descending keys into its array part and yields them in
// ascending order, so this stays packed; it is the packed growth path again.
attempt('descending-refused', 'local t = {} for i = 200000, 1, -1 do t[i] = i end return t',
	6 * MIB);

// A string key into a long list converts it to a hash and adds a zend_string.
attempt('list-then-string-refused',
	'local t = {} for i = 1, 200000 do t[i] = i end t.x = 1 return t', 10 * MIB);

// Sparse integer keys sit in a hash from the start.
attempt('sparse-refused', 'local t = {} for i = 1, 200000 do t[i * 7] = i end return t',
	12 * MIB);
?>
--EXPECT--
list: converted 200000
list: peak growth within the budget: true
list-refused: refused by the converter: true
list-refused: peak growth within the budget: true
descending-refused: refused by the converter: true
descending-refused: peak growth within the budget: true
list-then-string-refused: refused by the converter: true
list-then-string-refused: peak growth within the budget: true
sparse-refused: refused by the converter: true
sparse-refused: peak growth within the budget: true
