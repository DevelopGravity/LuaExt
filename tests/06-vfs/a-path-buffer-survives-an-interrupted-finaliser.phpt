--TEST--
A path canonicalised while the budget is tight leaks no scratch when a finaliser the collection runs is interrupted
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// io.open holds an emalloc'd canonicalisation buffer (about 6 KB here) across the
// charge for the path's box. A refused charge runs a full collection, which
// runs script finalisers; one interrupted at its first Lua call raises, and the
// longjmp would skip the efree. So the collection runs before the buffer is
// allocated, and no interrupt can skip its efree.
$cap = 768 * 1024;
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new MemoryFileSystem(),
	limits: new Limits(memoryBytes: $cap, cpuSeconds: null, wallClockSeconds: null),
	vfsQuota: new VfsQuota(maxOperations: 0, maxPathLength: 8000, maxPathDepth: 64),
));

$sandbox->registerLibrary('h', [
	'head' => static fn (): int => $cap - $sandbox->stats()->memoryBytes,
	'trip' => static function () use ($sandbox): void {
		$sandbox->interrupt();
	},
]);

$script = <<<'LUA'
	local segment = ("a"):rep(150)
	local parts = {}
	for i = 1, 40 do parts[i] = segment end
	local path = "/" .. table.concat(parts, "/")
	local function nop() return 1 end
	local keep = {}
	local n = 0
	while true do
		collectgarbage() collectgarbage()
		local room = h.head()
		if room <= 3000 then break end
		n = n + 1
		keep[n] = ("x"):rep(math.max(64, math.floor((room - 2500) / 2)))
	end
	setmetatable({}, { __gc = function() h.trip() nop() end })
	return io.open(path, "r")
LUA;

$aborted = 0;
$warmup = 20;
$calls = 200;

for ($i = 0; $i < $warmup + $calls; $i++) {
	if ($i === $warmup) {
		$before = memory_get_usage();
	}

	try {
		(void) $sandbox->eval($script);
	} catch (HostAbortError) {
		$aborted++;
	}
}

$growth = memory_get_usage() - $before;

echo "aborted: $aborted of ", $warmup + $calls, "\n";
// Without the collection ordering above, each aborted call leaks 8202 bytes (over
// 1.6 MB here); the control grows by ~19.
echo $growth < 100 * $calls ? "no leak\n" : "LEAK: $growth bytes\n";
$sandbox->close();
?>
--EXPECT--
aborted: 220 of 220
no leak
