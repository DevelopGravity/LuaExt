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

$shapes = [
	'list 20' => 'local t = {} for i = 1, 20 do t = {t, t} end return t',
	'list 25' => 'local t = {} for i = 1, 25 do t = {t, t} end return t',
	'hash 25' => 'local t = {} for i = 1, 25 do t = {a = t, b = t} end return t',
	'sparse 25' => 'local t = {[1000] = 1} for i = 1, 25 do t = {a = t, b = t} end return t',
];

// Ballast the host already holds, so a conversion that overshoots its charge
// reaches the uncatchable memory_limit fatal instead of squeaking under it.
$ballast = str_repeat('x', 8 * 1024 * 1024);

foreach ($shapes as $label => $script) {
	$sandbox = new Sandbox();

	try {
		(void) $sandbox->eval($script, '=dag');
		echo "$label: NOT REFUSED\n";
	} catch (MemoryLimitError $error) {
		echo "$label: refused\n";
	}

	// The refusal leaves the sandbox usable.
	var_dump($sandbox->eval('return 1')[0]);
}

?>
--EXPECT--
list 20: refused
int(1)
list 25: refused
int(1)
hash 25: refused
int(1)
sparse 25: refused
int(1)
