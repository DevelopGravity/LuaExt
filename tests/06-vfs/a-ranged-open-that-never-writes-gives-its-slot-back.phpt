--TEST--
A ranged "w" open that never creates its file gives the slot back, so the cap is not recounted per open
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

// A ranged open of a missing file takes a slot, and the handle gives that slot
// back when it closes without writing. Were the slot kept, a count at cap-1 would
// push every such open to the cap, and the next one would walk the whole
// namespace again, uncharged. (The one walk is the first count.) Without the
// release, each of two hundred ghost opens makes about 129 backend calls.
function walks(RangedMemoryFileSystem $backend): int
{
	return count(array_filter($backend->calls, static fn(string $call): bool => $call === 'list(/)'));
}

$files = [];

for ($i = 1; $i <= 99; $i++) {
	$files['/f' . $i] = 'x';
}

$backend = new RangedMemoryFileSystem($files);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFiles: 100),
));

(void) $sandbox->eval('for i = 1, 200 do io.open("/ghost", "w"):close() end');
echo 'walks after 200 ghost opens: ', walks($backend), "\n";
echo 'files: ', count($backend->files), "\n";

// Two handles on one missing path, one writes: the count ends exact.
$backend = new RangedMemoryFileSystem(['/a' => '1']);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFiles: 3),
));
(void) $sandbox->eval(<<<'LUA'
	local first = assert(io.open("/b", "w"))
	local second = assert(io.open("/b", "w"))
	first:write("1")
	first:close()
	second:close()
	assert(io.open("/c", "w")):write("2")
	LUA);

try {
	(void) $sandbox->eval('assert(io.open("/d", "w")):write("3")');
	echo "no refusal\n";
} catch (HostAbortError $exception) {
	echo 'refused: ', $exception->getMessage(), "\n";
}
?>
--EXPECTF--
walks after 200 ghost opens: 1
files: 99
refused: %Salready holds 3 file(s)%S
