--TEST--
os.rename onto the same file gives the file quota no slot back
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

// rename(2) onto the same file does nothing, and so does a case-insensitive
// disk renaming /a to /A. Both probes see a file, but no file went away, so
// neither may free a slot. Were thirty of them to, a three-file quota would hold
// thirty files.
final class NoOpRenameFileSystem implements FileSystem
{
	/** @var array<string, string> */
	public array $files = [];

	public function __construct(private readonly bool $caseInsensitive) {}

	private function key(string $path): string
	{
		return $this->caseInsensitive ? strtolower($path) : $path;
	}

	public function exists(string $path): bool { return isset($this->files[$this->key($path)]); }

	public function stat(string $path): ?FileStat
	{
		return $this->exists($path) ? new FileStat(strlen($this->files[$this->key($path)]), 0) : null;
	}

	public function read(string $path): string { return $this->files[$this->key($path)] ?? ''; }

	public function write(string $path, string $contents): void { $this->files[$this->key($path)] = $contents; }

	public function delete(string $path): void { unset($this->files[$this->key($path)]); }

	public function rename(string $from, string $to): void
	{
		if ($this->key($from) === $this->key($to)) {
			return;
		}

		$this->files[$this->key($to)] = $this->files[$this->key($from)];
		unset($this->files[$this->key($from)]);
	}

	/** @return list<string> */
	public function list(string $path): array
	{
		return array_map(static fn(string $name): string => ltrim($name, '/'), array_keys($this->files));
	}
}

foreach ([false, true] as $caseInsensitive) {
	$backend = new NoOpRenameFileSystem($caseInsensitive);
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: 3),
	));

	$script = $caseInsensitive
		? 'for i = 1, 30 do local n = "/f" .. i io.open(n, "w"):close() assert(os.rename(n, "/F" .. i)) end'
		: 'for i = 1, 30 do local n = "/f" .. i io.open(n, "w"):close() assert(os.rename(n, n)) end';

	try {
		(void) $sandbox->eval($script);
		echo "no refusal\n";
	} catch (HostAbortError $exception) {
		echo 'refused: ', $exception->getMessage(), "\n";
	}

	echo count($backend->files), "\n";
}

// A real merge of two files still gives the slot back.
$merging = new MemoryFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $merging,
	vfsQuota: new VfsQuota(maxFiles: 3),
));
(void) $sandbox->eval(<<<'LUA'
	for i = 1, 10 do
		io.open("/a", "w"):close()
		io.open("/b", "w"):close()
		assert(os.rename("/a", "/b"))
	end
	LUA);
echo implode(',', array_keys($merging->files)), "\n";
?>
--EXPECTF--
refused: %Salready holds 3 file(s)%S
3
refused: %Salready holds 3 file(s)%S
3
/b
