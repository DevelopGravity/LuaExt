--TEST--
A handle that was closed is not kept alive by the table of open handles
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

// The table of open handles is strong on purpose, so a closed handle that stays
// keyed in it can never be collected: it is a Lua allocation billed to
// memoryBytes that the script no longer holds. Each row runs many loops per
// call over several calls, collects fully on both sides, and reports how far
// the heap moved. A leak of ~125 bytes per handle makes 2000 loops grow by
// ~250 KB a call; a flat heap moves by a few KB at most.

$run = static function (string $label, string $loop, MemoryFileSystem $filesystem): void {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $filesystem,
		// The time limits are generous on purpose: this test is about memory, and
		// a slow runner must not end it early with a CpuLimitError.
		limits: new Limits(memoryBytes: 16 * 1024 * 1024, cpuSeconds: 30.0, wallClockSeconds: 60.0),
		vfsQuota: new VfsQuota(maxOperations: 0),
	));

	$script = <<<LUA
		collectgarbage("collect")
		local before = collectgarbage("count")
		for i = 1, 2000 do $loop end
		collectgarbage("collect")
		collectgarbage("collect")
		return collectgarbage("count") - before
		LUA;

	$growth = [];

	for ($call = 0; $call < 3; $call++) {
		$growth[] = $sandbox->eval($script)[0];
	}

	printf("%s: %s\n", $label, max($growth) < 32 ? 'flat' : 'GREW ' . json_encode($growth));
};

$run('io.lines to the end', 'for line in io.lines("/x") do end', new MemoryFileSystem(['/x' => "a\nb\n"]));

$refusingWrites = new MemoryFileSystem(['/w' => 'x']);
$refusingWrites->refuseOn = ['write'];

$run(
	'file:close() that is refused',
	'local f = io.open("/w", "r+") f:write("x") local ok = f:close() assert(ok == nil)',
	$refusingWrites,
);

$refusingReads = new MemoryFileSystem(['/x' => 'data']);
$refusingReads->refuseOn = ['read'];

$run(
	'open that is refused after the handle exists',
	'local f = io.open("/x", "r") assert(f == nil)',
	$refusingReads,
);
?>
--EXPECT--
io.lines to the end: flat
file:close() that is refused: flat
open that is refused after the handle exists: flat
