--TEST--
A read with thousands of formats stops at the CPU limit instead of crossing into the backend for every one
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

// Each format is one readRange() crossing that burns 0.6 ms of CPU, so the
// 9000 formats would take about 5 s. The limit is 0.2 s of CPU: the loop has to
// notice it between formats rather than when the whole read returns. The
// assertion is on the number of crossings, which no machine speed changes: a
// slow machine reaches the limit in fewer of them.
const FORMATS = 9000;

$filesystem = new BurningRangedFileSystem(['/big' => str_repeat('x', 20000)]);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: $filesystem,
	limits: new Limits(cpuSeconds: 0.2),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		local formats = {}
		for i = 1, 9000 do formats[i] = 1 end
		local file = io.open("/big")
		return select("#", file:read(table.unpack(formats)))
	LUA);
	print "RETURNED\n";
} catch (CpuLimitError) {
	print "CpuLimitError\n";
}

printf("fewer than half of the crossings happened: %s\n",
	var_export($filesystem->rangeCalls < FORMATS / 2, true));

// The sandbox is still usable: the file can be read again from a new call.
$sandbox->setLimits(new Limits(cpuSeconds: null));
[$length] = $sandbox->eval('local file = io.open("/big") local data = file:read(10) file:close() return #data');
var_dump($length);

$sandbox->close();

?>
--EXPECT--
CpuLimitError
fewer than half of the crossings happened: true
int(10)
