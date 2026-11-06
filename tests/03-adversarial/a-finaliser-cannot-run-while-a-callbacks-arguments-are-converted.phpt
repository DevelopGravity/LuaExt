--TEST--
A finaliser does not run while a callback's arguments are converted, even when the first function crossing allocates in Lua
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * Passing a function to the host for the first time creates the registry's refs
 * table, which allocates in Lua and so can step the collector. A finaliser that
 * ran in the middle of the conversion could rehash a table being walked. The
 * script counts finalisers before it makes a finalisable object unreachable and
 * crosses; the callback counts them again as it starts: none may have run in
 * between, while the arguments were being converted.
 *
 * Where a step lands is the collector's to decide, so on a stock build this
 * cannot fail reliably. Built with the interpreter's own forced-collection mode
 * (HARDMEMTESTS, a full cycle at every allocation) it fails without the park.
 */
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 60.0,
	wallClockSeconds: 60.0,
	memoryBytes: 64 * 1024 * 1024,
)));

$sandbox->registerLibrary('host', [
	'take' => static fn (mixed $argument, int $before): int => (int) $sandbox->getGlobal('finalised') - $before,
]);

$result = $sandbox->eval(<<<'LUA'
	finalised = 0
	local mt = {__gc = function() finalised = finalised + 1 end}
	local function crossing() end
	local before = finalised
	setmetatable({}, mt)
	return host.take(crossing, before)
LUA, '=main');

printf("finalisers run during the conversion: %d\n", $result[0]);
?>
--EXPECT--
finalisers run during the conversion: 0
