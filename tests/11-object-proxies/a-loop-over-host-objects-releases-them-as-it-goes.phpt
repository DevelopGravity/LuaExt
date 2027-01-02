--TEST--
A loop over host objects releases the ones it dropped when each callback returns, not at the end of the call
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Counts the instances that are alive, and the most that ever were at once.
final class Row
{
	public static int $live = 0;
	public static int $peak = 0;
	public static int $made = 0;

	#[LuaMethod]
	public function __construct()
	{
		self::$made++;
		self::$live++;
		self::$peak = max(self::$peak, self::$live);
	}

	#[LuaMethod]
	public static function make(): self
	{
		return new self();
	}

	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}

	public function __destruct()
	{
		self::$live--;
	}
}

const ROUNDS = 200000;

// The collector is asked by hand every 256 rounds, so the proxies the script
// dropped are finalised on a fixed schedule and the bound below does not depend on
// when Lua's own pacing happens to step. A deadline in the script ends the loop by
// itself if the limits fail.
$shapes = [
	'a host function' => 'local row = host.row()',
	'a static factory' => 'local row = Row.make()',
	'a constructor' => 'local row = Row.new()',
];

foreach ($shapes as $shape => $statement) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(memoryBytes: 32 << 20, cpuSeconds: 60.0, wallClockSeconds: 120.0),
	));
	$sandbox->registerClass(Row::class);
	$sandbox->registerLibrary('host', [
		'row' => static fn (): Row => new Row(),
	]);

	Row::$live = 0;
	Row::$peak = 0;
	Row::$made = 0;

	$script = <<<LUA
		for round = 1, %d do
			$statement
			if round %% 256 == 0 then
				collectgarbage("collect")
			end
		end
		return true
		LUA;

	$returned = $sandbox->eval(sprintf($script, ROUNDS))[0];

	// Evaluated when the call has returned: the peak is what the call itself reached.
	printf(
		"%s: returned %s, made %d, peak live %s\n",
		$shape,
		var_export($returned, true),
		Row::$made,
		Row::$peak < ROUNDS / 10 ? 'under a tenth of the rounds' : 'NEARLY ALL (' . Row::$peak . ')',
	);

	$sandbox->close();
	printf("  live after close: %d\n", Row::$live);
}

?>
--EXPECT--
a host function: returned true, made 200000, peak live under a tenth of the rounds
  live after close: 0
a static factory: returned true, made 200000, peak live under a tenth of the rounds
  live after close: 0
a constructor: returned true, made 200000, peak live under a tenth of the rounds
  live after close: 0
