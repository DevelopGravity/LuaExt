--TEST--
Errors whose finaliser a script removed still count against the memory limit until close
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// With every __gc removed Lua frees an error's userdata without a word, and the
// sandbox keeps the payload and its message until close. They are billed to its
// memory ledger when the error is made and stay billed, so a script that raises
// and drops errors in a loop meets its limit instead of growing the host for as
// long as its CPU budget lasts.
$memoryBytes = 4 * 1024 * 1024;
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(debugMutate: true, vfs: true),
	limits: new Limits(memoryBytes: $memoryBytes, cpuSeconds: 600.0, wallClockSeconds: 600.0),
	filesystem: new MemoryFileSystem(),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		for _, metatable in next, debug.getregistry() do
			if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then
				metatable.__gc = nil
			end
		end
		n = 0
		for i = 1, 600000 do
			pcall(io.open, "/f", "zz")
			n = i
		end
		LUA);
	$outcome = 'finished';
} catch (MemoryLimitError) {
	$outcome = 'MemoryLimitError';
}

$raised = $sandbox->eval('return n')[0];

printf("outcome: %s\n", $outcome);
printf("raised under 50000 errors: %s\n", var_export($raised < 50000, true));
// What the stripped errors left behind stays on the ledger until close, so it is
// the ledger that shows the bill, not the size of the process, which a sanitizer
// inflates.
printf("ledger still holds the errors: %s\n", var_export($sandbox->stats()->memoryBytes > intdiv($memoryBytes, 2), true));

$sandbox->close();

?>
--EXPECT--
outcome: MemoryLimitError
raised under 50000 errors: true
ledger still holds the errors: true
