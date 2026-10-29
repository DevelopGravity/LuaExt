--TEST--
An offset that would not fit a signed integer is refused before the backend sees it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// With maxFileBytes lifted, seek("set", maxinteger) then write("ab") put the
// position at 2^63 + 1, and the next read handed readRange() a NEGATIVE offset.
// Sibling of the negative-length refusal in check_range.
final class RecordingRangedFileSystem implements RangedFileSystem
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
		return '';
	}
	public function writeRange(string $path, int $offset, string $data): void
	{
		$this->calls[] = "writeRange $offset " . strlen($data);
	}
	public function truncate(string $path, int $size): void {}
}

$backend = new RecordingRangedFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFileBytes: 0),
));

var_dump($sandbox->eval(<<<'LUA'
	local f = io.open('/x', 'r+')
	f:seek('set', math.maxinteger)              -- the largest legal position
	local wrote, why = pcall(f.write, f, 'ab')  -- would end at 2^63 + 1
	local read, readWhy = pcall(f.read, f, 'l')
	local tail = f:read(0)                      -- zero bytes at the limit is fine
	return wrote, tostring(why):match('largest position') ~= nil,
	       read, tostring(readWhy):match('largest position') ~= nil
LUA));
var_dump($backend->calls);

$sandbox->close();

?>
--EXPECT--
array(4) {
  [0]=>
  bool(false)
  [1]=>
  bool(true)
  [2]=>
  bool(true)
  [3]=>
  bool(false)
}
array(2) {
  [0]=>
  string(33) "readRange 9223372036854775807 512"
  [1]=>
  string(31) "readRange 9223372036854775807 0"
}
