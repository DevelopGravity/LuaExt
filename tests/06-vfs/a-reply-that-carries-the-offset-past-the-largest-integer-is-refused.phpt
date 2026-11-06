--TEST--
A ranged reply that would carry the offset past the largest integer is a VfsError and leaves the handle usable
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// An honest backend answers readRange(PHP_INT_MAX, 512) with the bytes it was
// asked for. Advancing the handle by that reply would put the offset at
// 2^63 + 511 and break it, so the reply is refused as a VfsError.
final class FullReplyRangedFileSystem implements RangedFileSystem
{
	/** @var list<string> */
	public array $calls = [];

	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat { return new FileStat(0, 0); }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	/** @return list<string> */
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string
	{
		$this->calls[] = "readRange $offset $length";
		return str_repeat('a', $length);
	}
	public function writeRange(string $path, int $offset, string $data): void
	{
		$this->calls[] = "writeRange $offset " . strlen($data);
	}
	public function truncate(string $path, int $size): void {}
}

$backend = new FullReplyRangedFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFileBytes: 0),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		local f = io.open('/x', 'r+')
		f:seek('set', math.maxinteger)
		f:read('l')
	LUA);
	echo "no error\n";
} catch (VfsError $error) {
	echo "VfsError\n";
}

// The handle is still sane afterwards.
var_dump($sandbox->eval(<<<'LUA'
	local f = io.open('/y', 'r+')
	f:seek('set', math.maxinteger)
	pcall(f.read, f, 'l')
	local position = f:seek('cur')
	local seeked = f:seek('set', 4)
	local wrote = f:write('z')
	return position, seeked, wrote ~= nil
LUA));

$negative = array_filter($backend->calls, static fn (string $call): bool => str_contains($call, ' -'));
var_dump(count($negative));

$sandbox->close();

?>
--EXPECT--
VfsError
array(3) {
  [0]=>
  int(9223372036854775807)
  [1]=>
  int(4)
  [2]=>
  bool(true)
}
int(0)
