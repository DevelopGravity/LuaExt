--TEST--
A shared-table DAG under the default limits is refused instead of exhausting memory_limit
--EXTENSIONS--
luaext
--INI--
memory_limit=128M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Sandbox;

foreach ([20, 25] as $depth) {
	$sandbox = new Sandbox();

	try {
		(void) $sandbox->eval("local t = {} for i = 1, $depth do t = {t, t} end return t", '=dag');
		echo "depth $depth: NOT REFUSED\n";
	} catch (MemoryLimitError $error) {
		echo "depth $depth: refused\n";
	}

	// The refusal leaves the sandbox usable.
	var_dump($sandbox->eval('return 1')[0]);
}

?>
--EXPECT--
depth 20: refused
int(1)
depth 25: refused
int(1)
