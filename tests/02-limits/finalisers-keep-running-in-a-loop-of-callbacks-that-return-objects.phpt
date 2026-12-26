--TEST--
Finalisers still run in a loop whose allocations come from callback results, so object proxies stay bounded
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/** Counts how many are alive: a proxy's finaliser is what releases its object. */
final class Thing
{
	public static int $live = 0;

	#[LuaMethod]
	public function __construct()
	{
		self::$live++;
	}

	public function __destruct()
	{
		self::$live--;
	}
}

/*
 * Collector steps land inside the push of a callback's result, where finalisers
 * wait. Without a window for them afterwards a proxy is never finalised, the
 * objects pile up, and the memory limit ends a script that holds nothing.
 */
$shapes = [
	'object and list' => [
		static fn (): array => ['o' => new Thing(), 'l' => range(1, 20)],
		'for i = 1, 200000 do local o = h.make() end return true',
	],
	'object and a small table' => [
		static fn (): Thing => new Thing(),
		'for i = 1, 200000 do local o = h.make() local t = {i} end return true',
	],
];

foreach ($shapes as $name => [$callback, $script]) {
	Thing::$live = 0;

	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 30.0,
		wallClockSeconds: 50.0,
		memoryBytes: 1024 * 1024,
	)));
	$sandbox->registerClass(Thing::class);
	$sandbox->registerLibrary('h', ['make' => $callback]);

	try {
		$result = $sandbox->eval($script)[0];
	} catch (Throwable $error) {
		$result = get_class($error);
	}

	// What is still alive once the call has ended is what its proxies had not yet released.
	printf("%s: %s, bounded: %s\n", $name, var_export($result, true), var_export(Thing::$live < 20000, true));
	$sandbox->close();
}
?>
--EXPECT--
object and list: true, bounded: true
object and a small table: true, bounded: true
