--TEST--
A ranged write refused by the range check releases its payload charge, so a later allocation is not refused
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

// The payload box is released before the range error is raised. Only the box's
// own finaliser returns its charge, and an emergency collection never runs that
// finaliser, so the charge has to be returned explicitly. Without that release,
// three refused 1.5 MB writes make a 2.5 MB string fail under an 8 MB budget
// while the script holds nothing.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new RangedMemoryFileSystem(),
	limits: new Limits(memoryBytes: 8 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
	vfsQuota: new VfsQuota(maxOperations: 0, maxFileBytes: 1024 * 1024, maxTotalBytes: 0),
));

$caught = $sandbox->eval(<<<'LUA'
	local f = io.open("/x", "w")
	local big = ("x"):rep(1500000)
	local caught = 0
	for i = 1, 3 do
		if not pcall(f.write, f, big) then caught = caught + 1 end
	end
	big = nil
	f:close()
	return caught
LUA);
echo 'refused: ', $caught[0], "\n";

// Three surviving 1.5 MB charges plus this string do not fit in the budget.
echo $sandbox->eval('local s = ("y"):rep(2500000) return #s')[0], "\n";
$sandbox->close();
?>
--EXPECT--
refused: 3
2500000
