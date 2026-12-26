--TEST--
The maxFiles count walk stops at the limit that fired instead of finishing its crossings first
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// The first file a script creates makes the extension count the files that
// exist, which costs one stat() per entry the backend lists. A backend can list
// thousands of directories (and a script can make a key store that does), so the
// walk has to look at the limits between entries: asked of the host, a limit that
// fired is raised at the open that started the walk. Counted in crossings, not
// seconds: a walk that finishes makes all 5000.
final class BigDirectoryFileSystem implements FileSystem
{
	public int $stats = 0;

	public function exists(string $path): bool
	{
		return false;
	}

	public function stat(string $path): ?FileStat
	{
		$this->stats++;
		usleep(1000);

		return new FileStat(0, 0, isDirectory: true);
	}

	public function read(string $path): string
	{
		return '';
	}

	public function write(string $path, string $contents): void {}

	public function delete(string $path): void {}

	public function rename(string $from, string $to): void {}

	public function list(string $path): array
	{
		if ($path !== '/') {
			return [];
		}

		return array_map(static fn (int $number): string => 'dir' . $number, range(1, 5000));
	}
}

$backend = new BigDirectoryFileSystem();

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	limits: new Limits(wallClockSeconds: 0.2),
	vfsQuota: new VfsQuota(maxFiles: 4, maxOperations: 0, billWallTime: true),
));

try {
	(void) $sandbox->eval('return io.open("/created.txt", "w") ~= nil', '=walk');
	echo "NOT STOPPED\n";
} catch (WallClockLimitError) {
	echo "WallClockLimitError\n";
}

var_dump($backend->stats > 0);
var_dump($backend->stats < 1000);

$sandbox->close();

?>
--EXPECT--
WallClockLimitError
bool(true)
bool(true)
