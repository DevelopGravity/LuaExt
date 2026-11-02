--TEST--
A backend write() that throws during the call-end flush is cleared, the walk goes on and the call returns
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

final class ThrowingBackend implements FileSystem
{
	/** @var list<string> */
	public array $written = [];

	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		$this->written[] = $path;
		throw new RuntimeException('backend failed on ' . $path);
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

$backend = new ThrowingBackend();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
));

try {
	$result = $sandbox->eval(<<<'LUA'
		local first = io.open("/a", "w")
		first:write("one")
		local second = io.open("/b", "w")
		second:write("two")
		return 1
		LUA);
	echo "eval returned: ", json_encode($result), "\n";
} catch (Throwable $caught) {
	echo "ESCAPED: ", get_class($caught), "\n";
}

sort($backend->written);
echo "flushed: ", implode(",", $backend->written), "\n";
echo "script continues\n";
?>
--EXPECT--
eval returned: [1]
flushed: /a,/b
script continues
