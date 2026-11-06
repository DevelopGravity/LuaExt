--TEST--
Removing a file that is not there does not give the file quota a slot back
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// delete() of a missing path that returns quietly is a legal backend, and the
// sandbox must not count such an os.remove as freeing a slot. Were it to, forty
// of them would leave a three-file quota holding forty files.
final class IdempotentFileSystem implements FileSystem
{
	/** @var array<string, string> */
	public array $files = [];

	public function exists(string $path): bool { return array_key_exists($path, $this->files); }

	public function stat(string $path): ?FileStat
	{
		return array_key_exists($path, $this->files) ? new FileStat(strlen($this->files[$path]), 0) : null;
	}

	public function read(string $path): string { return $this->files[$path] ?? ''; }

	public function write(string $path, string $contents): void { $this->files[$path] = $contents; }

	public function delete(string $path): void { unset($this->files[$path]); }

	public function rename(string $from, string $to): void {}

	/** @return list<string> */
	public function list(string $path): array
	{
		return array_map(static fn(string $name): string => ltrim($name, '/'), array_keys($this->files));
	}
}

$backend = new IdempotentFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFiles: 3),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		io.open("/a", "w"):close()
		io.open("/b", "w"):close()
		for i = 1, 40 do os.remove("/missing") end
		io.open("/c", "w"):close()
		io.open("/d", "w"):close()
		LUA);
	echo "no refusal\n";
} catch (HostAbortError $exception) {
	echo 'refused: ', $exception->getMessage(), "\n";
}

echo implode(',', array_keys($backend->files)), "\n";

// A stat() that is the host failing surfaces as the host failure, not as a "no".
$failing = new MemoryFileSystem(['/x' => 'x']);
$failing->failOn = ['stat'];
$other = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $failing,
));

try {
	(void) $other->eval('return os.remove("/x")');
	echo "no exception\n";
} catch (Throwable $exception) {
	echo get_class($exception), ': ', $exception->getMessage(), "\n";
}

echo implode(',', array_keys($failing->files)), "\n";
?>
--EXPECTF--
refused: %Salready holds 3 file(s)%S
/a,/b,/c
RuntimeException: backend exploded during stat
/x
