--TEST--
A constructor that completes past a CPU deadline leaves an object that still destructs
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A constructor is marked failed while it runs, so a throw leaves an object
// nothing destructs. The mark must come off the moment the constructor
// returns: the interrupt delivered at the callback boundary right afterwards
// raises over a fully built object, and that object must still destruct.
//
// The constructor itself runs the budget out. The budget is far more than anything
// before it needs, or a slow runner would spend it before the constructor starts.

final class Built
{
	public static array $log = [];
	public static ?Sandbox $sandbox = null;

	#[LuaMethod]
	public function __construct()
	{
		while (self::$sandbox->stats()->cpuSeconds < 0.202) {
			for ($spin = 0; $spin < 500; $spin++) {
			}
		}

		self::$log[] = 'constructed';
	}

	public function __destruct()
	{
		self::$log[] = 'destruct';
	}
}

$breached = 0;

for ($i = 0; $i < 10; $i++) {
	Built::$log = [];

	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 20.0, billHostTime: true),
	));
	Built::$sandbox = $sandbox;
	$sandbox->registerClass(Built::class);

	try {
		(void) $sandbox->eval('local built = Built.new() return 1', '=ctor');
	} catch (CpuLimitError) {
		$breached++;
	}

	$sandbox->close();
	Built::$sandbox = null;
	gc_collect_cycles();

	if (Built::$log !== ['constructed', 'destruct']) {
		var_dump(Built::$log);
	}
}

printf("breached: %d\n", $breached);

?>
--EXPECT--
breached: 10
