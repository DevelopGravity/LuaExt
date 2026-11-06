--TEST--
A ranged write the range check refuses stays a catchable VfsError when the budget could not hold its copy
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// The range check runs before the payload is copied or charged, so a 2 MB write
// refused for exceeding maxFileBytes raises a VfsError a script can pcall, even
// under a 3 MiB budget that could not hold the payload's copy.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new RangedMemoryFileSystem(),
	limits: new Limits(memoryBytes: 3 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
	vfsQuota: new VfsQuota(maxOperations: 0, maxFileBytes: 1024 * 1024, maxTotalBytes: 0),
));

$caught = $sandbox->eval(<<<'LUA'
	local big = ("x"):rep(2000000)
	local f = io.open("/a", "w")
	local caught = 0
	for i = 1, 3 do
		local ok = pcall(f.write, f, big)
		if not ok then caught = caught + 1 end
	end
	big = nil
	f:close()
	collectgarbage()
	-- Nothing stayed charged: a fresh 2 MB string fits again.
	local again = ("y"):rep(2000000)
	return caught + (#again == 2000000 and 10 or 0)
LUA);
echo 'refused: ', $caught[0], "\n";

$sandbox->close();
?>
--EXPECT--
refused: 13
