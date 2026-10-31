--TEST--
A close whose backend write() adds bytes to the same handle is refused, never silently lossy
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The first write() the backend receives re-enters the sandbox and appends to
// the handle that is being flushed. Those bytes were not part of what was sent.
final class LateWritingFileSystem implements FileSystem
{
	public ?Sandbox $sandbox = null;

	/** @var array<string, string> */
	public array $files = [];

	private bool $armed = true;

	public function exists(string $path): bool { return isset($this->files[$path]); }

	public function stat(string $path): ?FileStat { return null; }

	public function read(string $path): string { return $this->files[$path]; }

	public function write(string $path, string $contents): void
	{
		$this->files[$path] = $contents;

		if ($this->armed && $this->sandbox !== null) {
			$this->armed = false;
			(void) $this->sandbox->eval('victim:write("late")');
		}
	}

	public function delete(string $path): void { unset($this->files[$path]); }

	public function rename(string $from, string $to): void {}

	/** @return list<string> */
	public function list(string $path): array { return array_keys($this->files); }
}

$backend = new LateWritingFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
));
$backend->sandbox = $sandbox;

$result = $sandbox->eval(<<<'LUA'
	victim = io.open('/t', 'w')
	victim:write('early')
	local ok, message = victim:close()
	return ok, message
LUA);
var_dump($result[0], is_string($result[1]));
var_dump($backend->files);

$sandbox->close();

?>
--EXPECTF--
NULL
bool(true)
array(1) {
  ["/t"]=>
  string(5) "early"
}
