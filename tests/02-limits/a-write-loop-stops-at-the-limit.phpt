--TEST--
A write with thousands of arguments stops at the CPU limit and keeps what it wrote
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/host-cpu-burner.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// One writeRange() per argument, 0.6 ms of CPU each, 9000 of them against a
// 0.2 s limit. The loop has to look at the limit between arguments.
const ARGUMENTS = 9000;

$filesystem = new BurningRangedFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $filesystem,
	limits: new Limits(cpuSeconds: 0.2),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		local arguments = {}
		for i = 1, 9000 do arguments[i] = "x" end
		local file = io.open("/w", "w")
		file:write(table.unpack(arguments))
		return 1
	LUA);
	print "RETURNED\n";
} catch (CpuLimitError) {
	print "CpuLimitError\n";
}

printf("fewer than half of the crossings happened: %s\n",
	var_export($filesystem->rangeCalls < ARGUMENTS / 2, true));

// Every write that reached the backend is in the file, one byte each, in order.
printf("the file holds exactly the bytes that were written: %s\n",
	var_export(strlen($filesystem->files['/w'] ?? '') === $filesystem->rangeCalls, true));

// The next call can use the file again and appends where it likes.
$sandbox->setLimits(new Limits(cpuSeconds: null));
[$written] = $sandbox->eval('local file = io.open("/w", "r+") file:seek("set", 0) file:write("AB") file:close() return 1');
var_dump($written, substr($filesystem->files['/w'], 0, 2));

$sandbox->close();

?>
--EXPECT--
CpuLimitError
fewer than half of the crossings happened: true
the file holds exactly the bytes that were written: true
int(1)
string(2) "AB"
