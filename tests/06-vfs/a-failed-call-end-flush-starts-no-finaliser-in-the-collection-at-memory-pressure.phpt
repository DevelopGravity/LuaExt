--TEST--
When the call-end flush failed, the collection that PHP's memory pressure asks for at the end of the call starts no finaliser, and the call ends with the flush's exception
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// With PHP's memory in the pressure zone the end of a call collects, which starts the script's
// finalisers. A finaliser that makes a host function throw a fatal exception would latch a
// breach that ends the call, in place of the exception the flush failed with. The flush's
// exception was kept first, and the call ends with it: the collection is not made.

final class Backend implements FileSystem
{
	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		throw new LogicException('the flush failed');
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

$kept = [];

while (memory_get_usage(true) < 58 * 1024 * 1024) {
	$kept[] = str_repeat('k', 1024 * 1024);
}

$finaliserCalls = 0;
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new Backend(),
	limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 40.0),
));
$sandbox->registerLibrary('host', [
	'fail' => static function () use (&$finaliserCalls): never {
		$finaliserCalls++;
		throw new DomainException('from the finaliser');
	},
]);

try {
	(void) $sandbox->eval(<<<'LUA'
		setmetatable({}, {__gc = function() host.fail() end})
		local file = io.open("/a", "w")
		file:write("data")
		return 1
		LUA);
	echo "returned\n";
} catch (Throwable $thrown) {
	echo $thrown::class, ': ', $thrown->getMessage(), '; previous: ', $thrown->getPrevious() === null ? 'none' : $thrown->getPrevious()::class, "\n";
}

echo 'finaliser calls: ', $finaliserCalls, "\n";
?>
--EXPECT--
LogicException: the flush failed; previous: none
finaliser calls: 0
