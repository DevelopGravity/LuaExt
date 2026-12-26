--TEST--
A path held in its box when a quota unwinds the call is released at close even when a script removed every finaliser
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// The path a script hands to io.open is held in a box on the stack while the file
// is opened, and every exit of the C function the code plans for empties the box
// by hand. A quota is not one of them: VfsQuota::$maxOperations is a fatal error
// raised at the second crossing into the backend (the existence check is the
// first, the read of the contents the second), and it abandons the frame with the
// box still full. With every finaliser removed Lua frees the box without a word,
// and the sandbox has to give back what it held when it closes.
const PATH_BYTES = 8000;

function runRound(): void
{
	$filesystem = new MemoryFileSystem();
	$filesystem->files['/' . str_repeat('d', PATH_BYTES)] = 'x';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, vfs: true),
		limits: new Limits(cpuSeconds: 20.0),
		filesystem: $filesystem,
		vfsQuota: new VfsQuota(maxPathLength: 8192, maxOperations: 1),
	));

	(void) $sandbox->eval(<<<'LUA'
		for _, metatable in next, debug.getregistry() do
			if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then
				metatable.__gc = nil
			end
		end
		LUA);

	try {
		(void) $sandbox->eval('local file = io.open("/" .. string.rep("d", ' . PATH_BYTES . '), "r")');
	} catch (HostAbortError) {
		// The quota: the box is left behind.
	}

	$sandbox->close();
}

for ($warmup = 0; $warmup < 3; $warmup++) {
	runRound();
}

gc_collect_cycles();
$before = memory_get_usage();

for ($round = 0; $round < 40; $round++) {
	runRound();
}

gc_collect_cycles();
$growth = memory_get_usage() - $before;

// A box left behind holds the 8 KB path: forty of them are over 300 KB.
printf("growth under 128 KiB: %s\n", var_export($growth < 128 * 1024, true));

?>
--EXPECT--
growth under 128 KiB: true
