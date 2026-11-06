--TEST--
A finaliser run by a ranged write's own payload charge cannot close or re-aim the handle under it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// Charging a write's payload at the memory budget forces a full collection,
// and a collection runs script finalisers in the middle of file:write. One that
// holds the file can close it (releasing the path the write was about to hand
// the backend) or seek it past anything the quota had judged. The write anchors
// its payload before it judges the handle, so the judgement sees the handle as
// the finaliser left it.
final class RecordingRangedFileSystem implements RangedFileSystem
{
	/** @var list<string> */
	public array $writes = [];

	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat { return new FileStat(0, 0); }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	/** @return list<string> */
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { return ''; }
	public function writeRange(string $path, int $offset, string $data): void
	{
		$this->writes[] = $path . '@' . $offset . '+' . strlen($data);
	}
	public function truncate(string $path, int $size): void {}
}

function run(string $finaliser): void
{
	$filesystem = new RecordingRangedFileSystem();
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $filesystem,
		limits: new Limits(memoryBytes: 4 * 1024 * 1024, cpuSeconds: null, wallClockSeconds: null),
		vfsQuota: new VfsQuota(maxOperations: 0, maxFileBytes: 4000000, maxTotalBytes: 0),
	));

	try {
		$result = $sandbox->eval(<<<LUA
			f = io.open("/a", "w")
			local payload = ("x"):rep(1500000)
			do
				local garbage = ("y"):rep(2000000)
				setmetatable({}, {__gc = function() $finaliser end})
				garbage = nil
			end
			local ok, err = pcall(f.write, f, payload)
			return ok, tostring(err)
LUA);
		echo json_encode($result), ' ', json_encode($filesystem->writes), "\n";
	} catch (Throwable $error) {
		echo get_class($error), " ", ' ', json_encode($filesystem->writes), "\n";
	}

	$sandbox->close();
}

run('f:close()');
run('f:seek("set", math.maxinteger)');
run('f:seek("set", 3000000)');
echo "survived\n";

?>
--EXPECT--
[false,"attempt to use a closed file"] []
[true,"file (\/a)"] ["\/a@0+1500000"]
[false,"A file range ending at byte 4500000 exceeds the 4000000 byte VfsQuota::$maxFileBytes"] []
survived
