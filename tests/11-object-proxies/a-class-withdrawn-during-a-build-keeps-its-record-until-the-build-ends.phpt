--TEST--
A class withdrawn during a build keeps its record valid until the build ends (guard allocator)
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Darwin' || !is_file('/usr/lib/libgmalloc.dylib')) {
	die('skip needs the macOS guard allocator');
}
?>
--ENV--
DYLD_INSERT_LIBRARIES=/usr/lib/libgmalloc.dylib
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The pin taken for a build is what keeps the record's memory valid while the
// autoloader unregisters its class; without it the build's own unpin reads
// freed memory. Silent on a forgiving allocator, so this variant runs under a
// guard allocator that faults the first stale read. The leak and message
// checks live in the sibling test.
$sandbox = new Sandbox(new SandboxConfig(
	limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 30.0),
));

spl_autoload_register(static function (string $class) use ($sandbox): void {
	if (str_starts_with($class, 'Guarded')) {
		$sandbox->unregister('G');
		eval("final class {$class} { public const int VALUE = 7; }");
	}
});

$withdrawn = 0;

for ($number = 1; $number <= 20; $number++) {
	eval("
		final class G{$number}
		{
			public int \$stamp = Guarded{$number}::VALUE;

			#[\\DevelopGravity\\LuaExt\\LuaMethod]
			public function __construct() {}
		}
	");
	$sandbox->registerClass("G{$number}", luaName: 'G');
	$message = $sandbox->eval('local ok, err = pcall(G.new) return tostring(err)')[0];
	$withdrawn += $message === 'G.new cannot run: its registration was withdrawn' ? 1 : 0;
}

echo "withdrawn: {$withdrawn}\n";

$sandbox->close();
?>
--EXPECTF--
%Awithdrawn: 20
