--TEST--
A buffered "w" open creates its file at close, and an over-counted quota heals at the cap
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

function sandboxFor(object $backend, int $maxFiles = 0): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: $maxFiles),
	));
}

// Buffered: the count was charged at open, so the file must exist at close.
$buffered = new MemoryFileSystem();
$sandbox = sandboxFor($buffered);
(void) $sandbox->eval('io.open("/new", "w"):close()');
var_dump($buffered->files);

// Ranged: nothing is created until a write, so ten empty opens against a quota
// of two over-count by ten. They must all pass, and the backend ends empty.
$ranged = new RangedMemoryFileSystem();
$sandbox = sandboxFor($ranged, 2);
(void) $sandbox->eval('for i = 1, 10 do io.open("/n" .. i, "w"):close() end');
var_dump(count($ranged->files));

// Genuinely full: refused, and by exactly one recount rather than a walk per try.
$full = new RangedMemoryFileSystem(['/one' => '1', '/two' => '2']);
$sandbox = sandboxFor($full, 2);

try {
	(void) $sandbox->eval('io.open("/three", "w")');
	echo "no refusal\n";
} catch (HostAbortError $exception) {
	echo 'refused: ', $exception->getMessage(), "\n";
}

$walks = count(array_filter($full->calls, static fn(string $call): bool => $call === 'list(/)'));
var_dump($walks);
?>
--EXPECTF--
array(1) {
  ["/new"]=>
  string(0) ""
}
int(0)
refused: %Salready holds 2 file(s)%S
int(1)
