--TEST--
A line read through a long file with no newline stops at the CPU limit between backend reads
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

// A line is read 512 bytes at a time, one readRange() per piece, until a
// newline turns up. With none in a 1 MiB file that is 2049 crossings of 0.6 ms
// of CPU each, far past the 0.2 s limit. The count of crossings is asserted, not
// the time taken.
const CROSSINGS_TO_THE_END = 2049;

$filesystem = new BurningRangedFileSystem(['/endless' => str_repeat('x', 1048576)]);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: $filesystem,
	limits: new Limits(cpuSeconds: 0.2),
));

try {
	(void) $sandbox->eval('local file = io.open("/endless") return #file:read("l")');
	print "RETURNED\n";
} catch (CpuLimitError) {
	print "CpuLimitError\n";
}

printf("fewer than half of the crossings happened: %s\n",
	var_export($filesystem->rangeCalls < CROSSINGS_TO_THE_END / 2, true));

// The handle table is intact: a fresh call opens and reads the same file.
$sandbox->setLimits(new Limits(cpuSeconds: null));
[$length] = $sandbox->eval('local file = io.open("/endless") local data = file:read(10) file:close() return #data');
var_dump($length);

$sandbox->close();

?>
--EXPECT--
CpuLimitError
fewer than half of the crossings happened: true
int(10)
