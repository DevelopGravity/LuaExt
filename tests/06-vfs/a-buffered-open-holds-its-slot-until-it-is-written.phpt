--TEST--
A buffered open of a missing file keeps its maxFiles slot through a recount until its flush or close writes it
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
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

function make(MemoryFileSystem $backend, int $handles): Sandbox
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

$open_then_write = <<<'LUA'
	local h = {}
	for i = 1, 40 do h[i] = io.open("/f" .. i, "w") end
	for i = 1, 40 do h[i]:write("x") h[i]:close() end
	LUA;

// Bounded handles: pending creates must still count at the recount.
$backend = new MemoryFileSystem();
attempt(make($backend, 16), $open_then_write);
echo 'bounded: ', count($backend->files), " file(s)\n";

// Unbounded handles: the same, with nothing but maxFiles to stop it.
$backend = new MemoryFileSystem();
attempt(make($backend, 0), $open_then_write);
echo 'unbounded: ', count($backend->files), " file(s)\n";

// A handle closed without ever being written to still creates its file, and a
// flush spends the slot so the later close does not charge twice.
$backend = new MemoryFileSystem();
attempt(make($backend, 0), <<<'LUA'
	local a = io.open("/a", "w") a:flush()
	local b = io.open("/b", "w") b:close()
	local c = io.open("/c", "w") c:write("x") c:close()
	a:close()
	local d = io.open("/d", "w")
	LUA);
echo 'exact: ', implode(',', array_keys($backend->files)), "\n";
?>
--EXPECT--
refused
bounded: 3 file(s)
refused
unbounded: 3 file(s)
refused
exact: /a,/b,/c
