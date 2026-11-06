--TEST--
The copies the filesystem layer holds for a script are billed to its memory budget
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;
use DevelopGravity\LuaExt\Limits;

// A ranged write hands the backend a host-side COPY of the script's bytes,
// anchored in a tiny Lua userdata. Lua's collector sees only the userdata, so a
// loop of 1 MB writes would leave hundreds of megabytes of copies waiting for a
// collection that never comes: without the charge, the Lua heap stays near
// 144 KB while PHP's peak reaches 1.7 GB. The copy is billed to memoryBytes and
// dropped as soon as the crossing returns.
final class DiscardingRangedFileSystem implements RangedFileSystem
{
	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat { return new FileStat(0, 0); }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	/** @return list<string> */
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { return ''; }
	public function writeRange(string $path, int $offset, string $data): void {}
	public function truncate(string $path, int $size): void {}
}

function make_sandbox(int $memoryBytes): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: new DiscardingRangedFileSystem(),
		limits: new Limits(memoryBytes: $memoryBytes, cpuSeconds: null, wallClockSeconds: null),
		vfsQuota: new VfsQuota(maxOperations: 0, maxFileBytes: 0, maxTotalBytes: 0),
	));
}

// Part 1: four hundred 1 MB writes neither pile up host memory nor trip the budget.
$sandbox = make_sandbox(16 * 1024 * 1024);
$before = memory_get_peak_usage(true);

var_dump($sandbox->eval(<<<'LUA'
	local s = ("x"):rep(1000000)
	local f = io.open("/a", "w")
	for i = 1, 400 do f:seek("set", 0) f:write(s) end
	return collectgarbage("count") < 2048
LUA));
var_dump(memory_get_peak_usage(true) - $before < 64 * 1024 * 1024);
$sandbox->close();

// Part 2: the ledger returns to where it started, and a refused charge leaves
// nothing behind to discharge twice.
$sandbox = make_sandbox(16 * 1024 * 1024);
$baseline = $sandbox->stats()->memoryBytes;

(void) $sandbox->eval('local f = io.open("/b", "w") local s = ("x"):rep(1000000) for i = 1, 50 do f:write(s) end');
(void) $sandbox->eval('collectgarbage() collectgarbage()');
var_dump(abs($sandbox->stats()->memoryBytes - $baseline) < 64 * 1024);
$sandbox->close();

$tight = make_sandbox((int) (1.5 * 1024 * 1024));
$tightBaseline = $tight->stats()->memoryBytes;

for ($attempt = 0; $attempt < 3; $attempt++) {
	try {
		(void) $tight->eval('local s = ("x"):rep(1000000) local f = io.open("/c", "w") f:write(s)');
		echo "NOT REFUSED\n";
	} catch (MemoryLimitError $error) {
		echo get_class($error) === MemoryLimitError::class ? "MemoryLimitError\n" : "other\n";
	}
}

var_dump($tight->eval('return 1'));
(void) $tight->eval('collectgarbage() collectgarbage()');
var_dump(abs($tight->stats()->memoryBytes - $tightBaseline) < 64 * 1024);
$tight->close();

?>
--EXPECT--
array(1) {
  [0]=>
  bool(true)
}
bool(true)
bool(true)
MemoryLimitError
MemoryLimitError
MemoryLimitError
array(1) {
  [0]=>
  int(1)
}
bool(true)
