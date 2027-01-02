--TEST--
What the sandbox keeps for each error value is billed to its memory ledger and given back when the error is released
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A refused io.open mode raises an error value the extension builds. Each one
// stands for a payload and a message the sandbox owns outside the Lua heap. When
// the finaliser runs they are released and the ledger returns to where it was.
// When a script has removed every __gc, Lua frees the userdata without a word and
// the sandbox keeps them until close, so they must stay on the bill: otherwise a
// script could pile them up outside its budget.
function ledger(bool $stripFinalisers, int $errors): array
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, vfs: true),
		limits: new Limits(memoryBytes: 64 << 20, cpuSeconds: 30.0),
		filesystem: new MemoryFileSystem(),
	));

	(void) $sandbox->eval('collectgarbage() collectgarbage()');
	$start = $sandbox->stats()->memoryBytes;

	$strip = $stripFinalisers
		? 'for _, metatable in next, debug.getregistry() do if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then metatable.__gc = nil end end'
		: '';
	(void) $sandbox->eval($strip . ' for i = 1, ' . $errors . ' do pcall(io.open, "/f", "zz") end collectgarbage() collectgarbage()');
	$kept = $sandbox->stats()->memoryBytes - $start;
	$sandbox->close();

	return [$kept];
}

[$normal] = ledger(false, 3000);
[$stripped] = ledger(true, 3000);

printf("released errors leave the ledger where it was: %s\n", var_export(abs($normal) < 16 * 1024, true));
printf("errors whose finaliser was removed stay on the bill: %s\n", var_export($stripped >= 3000 * 24, true));

?>
--EXPECT--
released errors leave the ledger where it was: true
errors whose finaliser was removed stay on the bill: true
