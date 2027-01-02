--TEST--
A backend write() that throws during the call-end flush does not stop the walk, and the call ends with the first exception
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
	// The walk's order is the table's, so what is checked is that the exception thrown is the first write()'s.
	echo "eval threw: ", get_class($caught), "\n";
	echo "the first write()'s exception on top: ", var_export($caught->getMessage() === 'backend failed on ' . $backend->written[0], true), "\n";
	echo "the second one beneath it: ", var_export($caught->getPrevious()?->getMessage() === 'backend failed on ' . $backend->written[1], true), "\n";
}

sort($backend->written);
echo "flushed: ", implode(",", $backend->written), "\n";
echo "script continues\n";
?>
--EXPECT--
eval threw: RuntimeException
the first write()'s exception on top: true
the second one beneath it: true
flushed: /a,/b
script continues
