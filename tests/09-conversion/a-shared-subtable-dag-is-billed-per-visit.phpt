--TEST--
A table that shares sub-tables is billed once per visit, so expanding it is refused
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// t = {t, t} twenty times is a handful of Lua tables and 2^20 PHP arrays once
// converted, because the converter detects cycles by ancestry and so expands a
// shared sub-table once per reference. Result conversion used to be unbilled:
// 278 MB of PHP peak at depth 20 and an uncatchable memory_limit fatal at 25.
// Every visit is now charged against memoryBytes, so the walk is refused after
// roughly headroom / node-cost visits.
// Array headers and reserved slots are billed too, so the peak stays within
// 16 MiB for a 4 MiB budget.

foreach ([20, 25] as $depth) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));

	memory_reset_peak_usage();
	$before = memory_get_usage();

	try {
		(void) $sandbox->eval("local t = {} for i = 1, $depth do t = {t, t} end return t", '=dag');
		echo "NOT REFUSED\n";
	} catch (MemoryLimitError $error) {
		printf("depth %d refused: %s\n", $depth, $error::class);
	}

	$growth = memory_get_peak_usage() - $before;
	printf("depth %d peak growth under 16 MiB: %s\n", $depth,
		var_export($growth < 16 * 1024 * 1024, true));

	// Refusing the walk must not have spent the budget.
	var_dump($sandbox->eval('return 1')[0]);
}

// The same doubling DAG with hash-shaped nodes: each node allocates a rounded
// data block, an index and two string keys, and the budget bounds the peak at
// about twice itself.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));

memory_reset_peak_usage();
$before = memory_get_usage();

try {
	(void) $sandbox->eval('local t = {} for i = 1, 25 do t = {a = t, b = t} end return t', '=dag');
	echo "hash NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "hash refused\n";
}

printf("hash peak growth under 2x budget: %s\n",
	var_export(memory_get_peak_usage() - $before < 8 * 1024 * 1024, true));

// A small DAG is still returned whole.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
[$small] = $sandbox->eval('local t = {} for i = 1, 4 do t = {t, t} end return t');
printf("depth 4 leaves: %d\n", count($small, COUNT_RECURSIVE));

?>
--EXPECT--
depth 20 refused: DevelopGravity\LuaExt\Exception\MemoryLimitError
depth 20 peak growth under 16 MiB: true
int(1)
depth 25 refused: DevelopGravity\LuaExt\Exception\MemoryLimitError
depth 25 peak growth under 16 MiB: true
int(1)
hash refused
hash peak growth under 2x budget: true
depth 4 leaves: 30
