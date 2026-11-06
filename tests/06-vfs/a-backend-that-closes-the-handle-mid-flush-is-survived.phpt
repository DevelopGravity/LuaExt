--TEST--
A buffered flush or close survives a backend that re-enters and closes or rewrites the handle
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// write() is a crossing into PHP, and eval() is not refused mid-call, so the
// backend can close (or write) the very handle whose buffer it was just handed.
// Flush and close read that handle again afterwards, so each must recheck it
// first: reading a handle the backend has already freed is a use after free.
final class ReenteringFileSystem implements FileSystem
{
	public ?Sandbox $sandbox = null;

	public ?string $armedScript = null;

	/** @var array<string, string> */
	public array $files = [];

	public function exists(string $path): bool { return array_key_exists($path, $this->files); }

	public function stat(string $path): ?FileStat { return null; }

	public function read(string $path): string { return $this->files[$path] ?? ''; }

	public function write(string $path, string $contents): void
	{
		$this->files[$path] = $contents;

		if ($this->armedScript !== null && $this->sandbox !== null) {
			$script = $this->armedScript;
			$this->armedScript = null;
			(void) $this->sandbox->eval($script);
		}
	}

	public function delete(string $path): void { unset($this->files[$path]); }

	public function rename(string $from, string $to): void {}

	/** @return list<string> */
	public function list(string $path): array { return []; }
}

$backend = new ReenteringFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
));
$backend->sandbox = $sandbox;

// Everything runs inside one eval each: the call-scoped sweep closes handles
// when an eval ends, so a handle must be opened, armed and used within it.

// 1. The handle dies during its own flush.
$backend->armedScript = 'victim:close()';
$result = $sandbox->eval(<<<'LUA'
	victim = io.open('/t', 'w')
	victim:write('hello')
	local ok, err = pcall(function() return victim:flush() end)
	return ok, tostring(err):match('closed file') ~= nil
LUA);
var_dump($result[0], $result[1]);

// 2. The handle is closed during its own close.
$backend->armedScript = 'victim:close()';
var_dump($sandbox->eval(<<<'LUA'
	victim = io.open('/t', 'w')
	victim:write('hello')
	return victim:close()
LUA));

// 3. The backend writes more bytes while the flush is in flight: they must
// not be marked as sent.
$backend->armedScript = 'victim:write("!")';
(void) $sandbox->eval(<<<'LUA'
	victim = io.open('/t', 'w')
	victim:write('hello')
	victim:flush()
	victim:close()
LUA);
var_dump($backend->files['/t']);

$sandbox->close();

?>
--EXPECT--
bool(false)
bool(true)
array(1) {
  [0]=>
  bool(true)
}
string(6) "hello!"
