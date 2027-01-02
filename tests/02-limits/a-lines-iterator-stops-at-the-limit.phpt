--TEST--
A lines() iterator given many formats stops at the CPU limit between formats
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

// One iterator step reads every format, one readRange() each, and a step takes
// at most 200 of them. At 4 ms of CPU a crossing a full step is 0.8 s against a
// 0.2 s limit, so the step itself has to look at the limit.
const FORMATS = 200;

foreach (['file:lines' => 'file:lines(table.unpack(formats))', 'io.lines' => 'io.lines("/data", table.unpack(formats))'] as $label => $iterator) {
	$filesystem = new BurningRangedFileSystem(['/data' => str_repeat('x', 100000)], 4000);
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true),
		filesystem: $filesystem,
		limits: new Limits(cpuSeconds: 0.2),
	));

	try {
		(void) $sandbox->eval(<<<LUA
			local formats = {}
			for i = 1, 200 do formats[i] = 1 end
			local file = io.open("/data")
			for first in {$iterator} do
				return first
			end
		LUA);
		print "$label: RETURNED\n";
	} catch (CpuLimitError) {
		print "$label: CpuLimitError\n";
	}

	printf("%s: fewer than half of the crossings happened: %s\n", $label,
		var_export($filesystem->rangeCalls < FORMATS / 2, true));

	// The file can still be opened and read by a call with no limit.
	$sandbox->setLimits(new Limits(cpuSeconds: null));
	[$length] = $sandbox->eval('local file = io.open("/data") local data = file:read(10) file:close() return #data');
	var_dump($length);

	$sandbox->close();
}

?>
--EXPECT--
file:lines: CpuLimitError
file:lines: fewer than half of the crossings happened: true
int(10)
io.lines: CpuLimitError
io.lines: fewer than half of the crossings happened: true
int(10)
