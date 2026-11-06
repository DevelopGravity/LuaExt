--TEST--
Renaming or removing a directory orphans the handles open on files beneath it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// A directory-shaped store, the way a disk directory backend behaves: write()
// creates parents, rename() and delete() of a directory take its children along.
// A handle on /d/x is orphaned by both, so a write through it is refused rather
// than writing the file back, uncharged.
final class TreeFileSystem implements FileSystem
{
	/** @var array<string, string> */
	public array $files = [];

	private function isDirectory(string $path): bool
	{
		foreach (array_keys($this->files) as $candidate) {
			if (str_starts_with($candidate, rtrim($path, '/') . '/')) {
				return true;
			}
		}

		return false;
	}

	public function exists(string $path): bool { return isset($this->files[$path]) || $this->isDirectory($path); }

	public function stat(string $path): ?FileStat
	{
		if (isset($this->files[$path])) {
			return new FileStat(strlen($this->files[$path]), 0);
		}

		return $this->isDirectory($path) ? new FileStat(0, 0, true) : null;
	}

	public function read(string $path): string { return $this->files[$path] ?? throw new VfsError('no such file'); }

	public function write(string $path, string $contents): void { $this->files[$path] = $contents; }

	public function delete(string $path): void
	{
		$found = isset($this->files[$path]);
		unset($this->files[$path]);

		foreach (array_keys($this->files) as $candidate) {
			if (str_starts_with($candidate, $path . '/')) {
				unset($this->files[$candidate]);
				$found = true;
			}
		}

		if (!$found) {
			throw new VfsError('no such file');
		}
	}

	public function rename(string $from, string $to): void
	{
		if (isset($this->files[$from])) {
			$this->files[$to] = $this->files[$from];
			unset($this->files[$from]);

			return;
		}

		$moved = false;

		foreach (array_keys($this->files) as $candidate) {
			if (str_starts_with($candidate, $from . '/')) {
				$this->files[$to . substr($candidate, strlen($from))] = $this->files[$candidate];
				unset($this->files[$candidate]);
				$moved = true;
			}
		}

		if (!$moved) {
			throw new VfsError('no such file');
		}
	}

	/** @return list<string> */
	public function list(string $path): array
	{
		$prefix = rtrim($path, '/') . '/';
		$names = [];

		foreach (array_keys($this->files) as $candidate) {
			if (str_starts_with($candidate, $prefix)) {
				$names[explode('/', substr($candidate, strlen($prefix)))[0]] = true;
			}
		}

		return array_keys($names);
	}
}

foreach (['rename', 'remove'] as $variant) {
	$backend = new TreeFileSystem();
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: 3),
	));

	$result = $sandbox->eval(<<<LUA
		local variant = "$variant"
		local refused = 0
		for i = 1, 20 do
			local f = assert(io.open("/d/x", "w")) f:write("x") f:close()
			local handle = assert(io.open("/d/x", "w"))
			if variant == "rename" then
				assert(os.rename("/d", "/moved" .. i))
			else
				assert(os.remove("/d"))
			end
			local wrote, why = handle:write("y")
			local closed, closeWhy = handle:close()
			if (wrote == nil and tostring(why):find("removed or renamed"))
				or (closed == nil and tostring(closeWhy):find("removed or renamed")) then
				refused = refused + 1
			end
			if variant == "rename" then
				assert(os.remove("/moved" .. i))
			end
		end
		return refused
		LUA, '=directories');

	echo $variant, ' refused: ', $result[0], "\n";
	echo $variant, ' files left: ', count($backend->files), "\n";
}

// "/d" must not orphan a handle on "/dx".
$backend = new TreeFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
));
$result = $sandbox->eval(<<<'LUA'
	local f = assert(io.open("/d/x", "w")) f:write("x") f:close()
	local sibling = assert(io.open("/dx", "w"))
	assert(os.remove("/d"))
	assert(sibling:write("kept"))
	assert(sibling:close())
	return true
	LUA);
echo $backend->files['/dx'], "\n";
?>
--EXPECT--
rename refused: 20
rename files left: 0
remove refused: 20
remove files left: 0
kept
