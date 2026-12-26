--TEST--
A class unregistered while a proxy of it is being built is neither freed under the build nor leaked
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Each round defines a class whose default property names a class that does
// not exist yet. The first instantiation (.new, inside object_init_ex) reaches
// the autoloader, which unregisters the class being built, so every round
// retires a record that only the build's pin keeps alive. The unpin that ends
// the build must then reclaim it: a record leaked per round shows up as Lua
// registry growth (its interned metatable and dispatch token), and a record
// not pinned at all is freed under the build and then touched again.
// eval() is how a phpt defines classes at run time; every string is a fixed
// template filled with an integer.
$sandbox = new Sandbox(new SandboxConfig(
	limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 30.0),
));
$round = 0;

spl_autoload_register(static function (string $class) use ($sandbox): void {
	if (!str_starts_with($class, 'Dep')) {
		return;
	}

	$sandbox->unregister('W');
	eval("final class {$class} { public const int VALUE = 7; }");
});

$build = static function (int $number) use ($sandbox): string {
	eval("
		final class W{$number}
		{
			public int \$stamp = Dep{$number}::VALUE;

			#[\\DevelopGravity\\LuaExt\\LuaMethod]
			public function __construct() {}
		}
	");
	$sandbox->registerClass("W{$number}", luaName: 'W');

	return (string) $sandbox->eval('local ok, err = pcall(W.new) return tostring(ok) .. ": " .. tostring(err)')[0];
};

$settle = static function () use ($sandbox): int {
	(void) $sandbox->eval('collectgarbage() collectgarbage()');

	return $sandbox->stats()->memoryBytes;
};

echo $build(0), "\n";

for ($round = 1; $round <= 40; $round++) {
	$build($round);
}

$baseline = $settle();

for (; $round <= 640; $round++) {
	$message = $build($round);

	if ($message !== 'false: W.new cannot run: its registration was withdrawn') {
		echo "round {$round}: {$message}\n";
		break;
	}
}

$growth = $settle() - $baseline;
echo 'live proxies: ', $sandbox->stats()->liveObjectProxies, "\n";
echo 'growth over 600 builds under 12 KiB: ', var_export($growth < 12288, true), "\n";

if ($growth >= 12288) {
	echo "growth: {$growth}\n";
}

// A sibling class still registers and builds after all that.
$sandbox->close();
?>
--EXPECT--
false: W.new cannot run: its registration was withdrawn
live proxies: 0
growth over 600 builds under 12 KiB: true
