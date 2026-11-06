--TEST--
A destructor the cycle collector runs while a proxy is constructed cannot catch a finaliser's fatal in its nested getGlobal()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/** A registered host class: constructing one from Lua is the window under test. */
final class Widget
{
	#[LuaMethod]
	public function __construct()
	{
	}
}

/**
 * A garbage cycle. When the collector frees it, the destructor is host PHP that
 * runs mid-construction, with no callback frame open, and re-enters the sandbox.
 */
final class Cycle
{
	public static ?Sandbox $sandbox = null;
	public static string $mode = 'getGlobal';

	/** @var array<string, true> */
	public static array $caught = [];

	public static int $destructed = 0;

	public ?Cycle $self = null;

	public function __construct(public readonly bool $reenters)
	{
		$this->self = $this;
	}

	public function __destruct()
	{
		if (!$this->reenters) {
			return;
		}

		self::$destructed++;

		try {
			if (self::$mode === 'eval') {
				(void) self::$sandbox->eval('collectgarbage() collectgarbage() return 1', '=inner');
			} else {
				/* Each fresh name allocates in Lua, so the collector steps and finalisers come due. */
				for ($index = 0; $index < 20000; $index++) {
					try {
						(void) self::$sandbox->getGlobal('missing' . $index);
					} catch (Throwable $error) {
						self::$caught[(new ReflectionClass($error))->getShortName()] = true;
					}
				}
			}
		} catch (Throwable $error) {
			self::$caught[(new ReflectionClass($error))->getShortName()] = true;
		}
	}
}

foreach (['getGlobal'] as $mode) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 20.0,
		wallClockSeconds: 25.0,
		memoryBytes: 64 * 1024 * 1024,
	)));
	$sandbox->registerClass(Widget::class);

	Cycle::$sandbox = $sandbox;
	Cycle::$mode = $mode;
	Cycle::$caught = [];
	Cycle::$destructed = 0;

	/* Fill the collector's root buffer with garbage cycles, one of which re-enters. */
	gc_collect_cycles();
	gc_disable();
	new Cycle(true);

	for ($index = 0; $index < 12000; $index++) {
		new Cycle(false);
	}

	gc_enable();

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			local garbage
			for i = 1, 20000 do
				garbage = {string.rep("x", 64), i}
				Widget.new()
			end
			return "SCRIPT CONTINUED probe=" .. probe
		LUA, '=outer');
		printf("%s: outer eval returned %s\n", $mode, $result[0]);
	} catch (Throwable $error) {
		printf("%s: outer eval threw %s\n", $mode, (new ReflectionClass($error))->getShortName());
	}

	printf("destructor ran: %s\n", Cycle::$destructed > 0 ? 'yes' : 'no');
	printf("destructor's nested call caught: %s\n", implode(', ', array_keys(Cycle::$caught)) ?: 'nothing');
	$sandbox->close();
}
?>
--EXPECT--
getGlobal: outer eval threw FeatureNotGrantedError
destructor ran: yes
destructor's nested call caught: nothing
