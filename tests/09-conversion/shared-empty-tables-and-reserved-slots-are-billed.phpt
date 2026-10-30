--TEST--
Empty shared tables and over-reserved arrays are not free to convert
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

function attempt(string $label, string $script): void
{
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024)));

	memory_reset_peak_usage();
	$before = memory_get_usage();

	try {
		(void) $sandbox->eval($script, '=' . $label);
		echo "$label: NOT REFUSED\n";
	} catch (MemoryLimitError) {
		echo "$label: refused\n";
	}

	printf("$label: peak growth under 24 MiB: %s\n",
		var_export(memory_get_peak_usage() - $before < 24 * 1024 * 1024, true));
}

// 100k references to one empty table: the Lua side is one table and a 1.6 MB
// array, the PHP side was 100k arrays charged only for their parent's bucket.
attempt('empty', 'local e = {} local t = {} for i = 1, 100000 do t[i] = e end return t');

// rawlen is a border, and a 1024-slot array part with only its last slot set
// reports 1024 once a length query has left the hint on the last slot. array_init_size() reserved that many slots per table while the
// charge covered the one element present.
attempt('reserved', 'local s = {} for i = 1, 1024 do s[i] = true end local _ = #s '
	. 'for i = 1, 1023 do s[i] = nil end '
	. 'local t = {} for i = 1, 2000 do t[i] = s end return t');

?>
--EXPECT--
empty: refused
empty: peak growth under 24 MiB: true
reserved: refused
reserved: peak growth under 24 MiB: true
