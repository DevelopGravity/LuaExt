--TEST--
A require that searches thousands of module paths stops at the CPU limit between paths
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

// The host lists 9000 patterns and none of them matches, so one require() asks
// the backend exists() 9000 times at 0.6 ms of CPU each against a 0.2 s limit.
// The search has to look at the limit between patterns.
const PATTERNS = 9000;

$filesystem = new BurningFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, require: true),
	filesystem: $filesystem,
	modulePaths: array_map(static fn (int $number): string => "/d{$number}/?.lua", range(1, PATTERNS)),
	limits: new Limits(cpuSeconds: 0.2),
));

try {
	(void) $sandbox->eval('return require("missing")');
	print "RETURNED\n";
} catch (CpuLimitError) {
	print "CpuLimitError\n";
}

printf("fewer than half of the crossings happened: %s\n",
	var_export($filesystem->existsCalls < PATTERNS / 2, true));

$sandbox->close();

?>
--EXPECT--
CpuLimitError
fewer than half of the crossings happened: true
