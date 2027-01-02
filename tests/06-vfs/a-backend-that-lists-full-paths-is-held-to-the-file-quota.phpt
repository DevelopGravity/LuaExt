--TEST--
VfsQuota::$maxFiles counts the entries of list() that are full paths, and never stats one that points elsewhere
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

/**
 * A flat map of path => contents whose list() answers with full paths: either
 * every file beneath the directory (the shape a prefix filter over the map
 * gives), the direct children only, or an answer fixed per directory.
 */
final class FullPathFileSystem implements FileSystem
{
	/** @var list<string> */
	public array $statCalls = [];

	/** @var list<string> */
	public array $listCalls = [];

	/**
	 * @param array<string, string> $files
	 * @param array<string, list<string>>|null $listings Answer list() with these, by directory.
	 * @param list<string> $directories Paths stat() reports as directories besides those the files imply.
	 */
	public function __construct(
		public array $files = [],
		private readonly bool $directChildrenOnly = false,
		private readonly ?array $listings = null,
		private readonly array $directories = [],
	) {
	}

	public function exists(string $path): bool
	{
		return array_key_exists($path, $this->files);
	}

	public function stat(string $path): ?FileStat
	{
		$this->statCalls[] = $path;

		if (in_array($path, $this->directories, true)) {
			return new FileStat(0, 0, isDirectory: true);
		}

		if (array_key_exists($path, $this->files)) {
			return new FileStat(strlen($this->files[$path]), 0);
		}

		foreach (array_keys($this->files) as $candidate) {
			if (str_starts_with($candidate, rtrim($path, '/') . '/')) {
				return new FileStat(0, 0, isDirectory: true);
			}
		}

		return null;
	}

	public function read(string $path): string
	{
		return $this->files[$path] ?? '';
	}

	public function write(string $path, string $contents): void
	{
		$this->files[$path] = $contents;
	}

	public function delete(string $path): void
	{
		unset($this->files[$path]);
	}

	public function rename(string $from, string $to): void
	{
		$this->files[$to] = $this->files[$from];
		unset($this->files[$from]);
	}

	public function list(string $path): array
	{
		$this->listCalls[] = $path;

		if ($this->listings !== null) {
			return $this->listings[$path] ?? [];
		}

		$prefix = rtrim($path, '/') . '/';
		$entries = [];

		foreach (array_keys($this->files) as $candidate) {
			if (!str_starts_with($candidate, $prefix)) {
				continue;
			}

			$rest = substr($candidate, strlen($prefix));

			if ($this->directChildrenOnly) {
				$entries[$prefix . explode('/', $rest)[0]] = true;
			} else {
				$entries[$candidate] = true;
			}
		}

		return array_keys($entries);
	}
}

function make(FileSystem $backend, int $maxFiles): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		vfsQuota: new VfsQuota(maxFiles: $maxFiles),
	));
}

function create(Sandbox $sandbox, string $path): string
{
	try {
		(void) $sandbox->eval(sprintf('local f = assert(io.open("%s", "w")) f:write("x") f:close()', $path));

		return 'created';
	} catch (HostAbortError $exception) {
		return 'refused';
	}
}

// (1) Every file beneath the directory, as full paths, with maxFiles 2.
$backend = new FullPathFileSystem();
$sandbox = make($backend, 2);
echo '1 first:  ', create($sandbox, '/one'), "\n";
echo '1 second: ', create($sandbox, '/two'), "\n";
echo '1 third:  ', create($sandbox, '/three'), "\n";
echo '1 files:  ', count($backend->files), "\n";
$fresh = make($backend, 2);
echo '1 new sandbox, same backend: ', create($fresh, '/four'), "\n";

// (2) Direct children as full paths, with files in a subdirectory.
$backend = new FullPathFileSystem(['/top' => 'x', '/dir/a' => 'x', '/dir/b' => 'x'], directChildrenOnly: true);
echo '2 three files, maxFiles 3: ', create(make($backend, 3), '/new'), "\n";
echo '2 three files, maxFiles 4: ', create(make($backend, 4), '/new'), "\n";

// (3) Plain names are unchanged.
$names = new MemoryFileSystem(['/a' => 'x', '/b' => 'x']);
echo '3 two names, maxFiles 2: ', create(make($names, 2), '/c'), "\n";
echo '3 two names, maxFiles 3: ', create(make($names, 3), '/c'), "\n";

// (4) Entries elsewhere count once each and are never statted: an absolute
// path outside the directory, and paths with an empty, '.' or '..' component.
$elsewhere = ['/other/x', '../x', 'a/../..', '/dir/', '/dir//y', '/dir/./z'];
$backend = new FullPathFileSystem(listings: ['/' => ['dir'], '/dir' => $elsewhere], directories: ['/dir']);
echo '4 six entries, maxFiles 6: ', create(make($backend, 6), '/new'), "\n";
$backend = new FullPathFileSystem(listings: ['/' => ['dir'], '/dir' => $elsewhere], directories: ['/dir']);
echo '4 six entries, maxFiles 7: ', create(make($backend, 7), '/new'), "\n";
echo '4 statted: ', implode(',', array_diff($backend->statCalls, ['/dir', '/new'])) ?: 'none', "\n";

// (5) Relative recursive listings are held to the quota.
$files = ['/top' => 'x', '/sub/b.txt' => 'x', '/sub/c.txt' => 'x'];
$listings = ['/' => ['top', 'sub/b.txt', 'sub/c.txt']];
echo '5 three files, maxFiles 3: ', create(make(new FullPathFileSystem($files, listings: $listings), 3), '/new'), "\n";
echo '5 three files, maxFiles 4: ', create(make(new FullPathFileSystem($files, listings: $listings), 4), '/new'), "\n";

// (6) A descendant that is a directory is not a file, and is not walked.
$files = ['/top' => 'x', '/sub/inner/f' => 'x'];
$listings = ['/' => ['top', 'sub/inner'], '/sub/inner' => ['f']];
$backend = new FullPathFileSystem($files, listings: $listings);
echo '6 one file and a directory, maxFiles 1: ', create(make($backend, 1), '/new'), "\n";
echo '6 one file and a directory, maxFiles 2: ', create(make($backend, 2), '/new'), "\n";
echo '6 walked: ', in_array('/sub/inner', $backend->listCalls, true) ? 'yes' : 'no', "\n";

// (7) A directory named with a '/' behind it is that directory, and its files count.
$files = ['/top' => 'x', '/sub/b.txt' => 'x', '/sub/c.txt' => 'x'];
foreach (['name' => 'sub/', 'full path' => '/sub/'] as $shape => $entry) {
	$listings = ['/' => ['top', $entry], '/sub' => ['b.txt', 'c.txt']];
	echo "7 $shape, three files, maxFiles 3: ", create(make(new FullPathFileSystem($files, listings: $listings), 3), '/new'), "\n";
	echo "7 $shape, three files, maxFiles 4: ", create(make(new FullPathFileSystem($files, listings: $listings), 4), '/new'), "\n";
}
?>
--EXPECT--
1 first:  created
1 second: created
1 third:  refused
1 files:  2
1 new sandbox, same backend: refused
2 three files, maxFiles 3: refused
2 three files, maxFiles 4: created
3 two names, maxFiles 2: refused
3 two names, maxFiles 3: created
4 six entries, maxFiles 6: refused
4 six entries, maxFiles 7: created
4 statted: none
5 three files, maxFiles 3: refused
5 three files, maxFiles 4: created
6 one file and a directory, maxFiles 1: refused
6 one file and a directory, maxFiles 2: created
6 walked: no
7 name, three files, maxFiles 3: refused
7 name, three files, maxFiles 4: created
7 full path, three files, maxFiles 3: refused
7 full path, three files, maxFiles 4: created
