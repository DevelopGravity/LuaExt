--TEST--
A file a script leaves open is saved when its call ends, and an exception that destroys the sandbox afterwards neither saves it again nor loses it
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

final class RecordingBackend implements FileSystem
{
	/** @var list<string> */
	public array $written = [];

	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		$this->written[] = $path . '=' . $contents;
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

function leavesAFileOpen(RecordingBackend $backend): never
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));
	(void) $sandbox->eval('file = io.open("/a", "w") file:write("one")');
	echo "after the call: ", implode(",", $backend->written), "\n";

	throw new LogicException('own');
}

$backend = new RecordingBackend();

try {
	leavesAFileOpen($backend);
} catch (LogicException $caught) {
	echo "caught ", $caught->getMessage(), ", previous: ", var_export($caught->getPrevious(), true), "\n";
}

echo "saved: ", implode(",", $backend->written), "\n";
?>
--EXPECT--
after the call: /a=one
caught own, previous: NULL
saved: /a=one
