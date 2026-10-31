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
	} catch (MemoryLimitError) {
		echo "$label: refused\n";
	}

	printf("$label: peak growth within 2x budget: %s\n",
		var_export(memory_get_peak_usage() - $before < 2 * $budget, true));
}

// Growth of a packed array: the slots the fast path skips are still paid for
// by the insert that doubles the table.
attempt('list', 'local t = {} for i = 1, 200000 do t[i] = i end return t', 64 * 1024 * 1024);
attempt('list-refused', 'local t = {} for i = 1, 200000 do t[i] = i end return t', 3 * 1024 * 1024);

// Descending keys never fit a packed table and convert it to a hash.
attempt('descending-refused', 'local t = {} for i = 200000, 1, -1 do t[i] = i end return t',
	3 * 1024 * 1024);

// A string key into a long list converts it to a hash and adds a zend_string.
attempt('list-then-string-refused',
	'local t = {} for i = 1, 200000 do t[i] = i end t.x = 1 return t', 3 * 1024 * 1024);

// Sparse integer keys sit in a hash from the start.
attempt('sparse-refused', 'local t = {} for i = 1, 200000 do t[i * 7] = i end return t',
	3 * 1024 * 1024);
?>
--EXPECT--
list: converted 200000
list: peak growth within 2x budget: true
list-refused: refused
list-refused: peak growth within 2x budget: true
descending-refused: refused
descending-refused: peak growth within 2x budget: true
list-then-string-refused: refused
list-then-string-refused: peak growth within 2x budget: true
sparse-refused: refused
sparse-refused: peak growth within 2x budget: true
