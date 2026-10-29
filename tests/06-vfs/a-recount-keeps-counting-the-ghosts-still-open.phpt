--TEST--
A recount at the cap still counts open ghost handles, whether they close empty or write afterwards
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

function make(RangedMemoryFileSystem $backend, int $handles): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: 3, maxOpenHandles: $handles),
	));
}

function attempt(Sandbox $sandbox, string $script): void
{
	try {
		(void) $sandbox->eval($script);
		echo "no refusal\n";
	} catch (HostAbortError $exception) {
		echo "refused\n";
	}
}

// Variant A: two ghosts are open while a real file is made, so the recount that
// the next open triggers must still count them. Releasing them afterwards must
// then hand back exactly their two slots, not more.
$backend = new RangedMemoryFileSystem();
$sandbox = make($backend, 16);
attempt($sandbox, <<<'LUA'
	g1 = io.open("/g1", "w")
	g2 = io.open("/g2", "w")
	io.open("/a1", "w"):write("x")
	io.open("/a2", "w")
	LUA);
echo 'A files after refusal: ', count($backend->files), "\n";
attempt($sandbox, <<<'LUA'
	for i = 1, 3 do
		local file = io.open("/b" .. i, "w")
		file:write("x")
		file:close()
	end
	LUA);
echo 'A files at the end: ', count($backend->files), "\n";

// Variant B: with no handle bound, many ghosts cannot be opened past the cap and
// so cannot all write later.
$backend = new RangedMemoryFileSystem();
$sandbox = make($backend, 0);
attempt($sandbox, <<<'LUA'
	local g = {}
	for i = 1, 15 do g[i] = io.open("/g" .. i, "w") end
	for i = 1, 15 do g[i]:write("x") g[i]:close() end
	LUA);
echo 'B files: ', count($backend->files) <= 3 ? 'within the cap' : 'past the cap', "\n";
?>
--EXPECTF--
refused
A files after refusal: 1
refused
A files at the end: 3
refused
B files: within the cap
