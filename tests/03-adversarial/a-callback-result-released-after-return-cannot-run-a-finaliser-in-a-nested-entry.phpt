--TEST--
A destructor released with a callback's result cannot catch a finaliser's fatal in its nested eval()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * An instance of a class that is not registered with the sandbox: converting it
 * is refused, so it dies in the release of the callback's result, after the
 * callback has returned. Its destructor is host PHP that re-enters the sandbox.
 */
final class Unregistered
{
	public static ?Sandbox $sandbox = null;

	/** @var array<string, true> */
	public static array $caught = [];

	public function __destruct()
	{
		try {
			(void) self::$sandbox->eval('collectgarbage() collectgarbage() return 1', '=inner');
		} catch (Throwable $error) {
			self::$caught[(new ReflectionClass($error))->getShortName()] = true;
		}
	}
}

/*
 * The outer script holds a finaliser that probes a withheld feature. If the
 * nested eval() the destructor makes ran it, its FeatureNotGrantedError would
 * latch on the nested call and be swallowed by the destructor's catch, which
 * would hand the destructor the probe's answer. The finaliser must wait for the
 * outer window, so the destructor's catch sees nothing. (The refused conversion
 * is itself fatal to the outer call, so that is what the outer eval() reports.)
 */
foreach ([false, true] as $billHostTime) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 10.0,
		wallClockSeconds: 20.0,
		memoryBytes: 8 * 1024 * 1024,
		billHostTime: $billHostTime,
	)));

	Unregistered::$sandbox = $sandbox;
	Unregistered::$caught = [];

	$sandbox->registerLibrary('host', [
		'make' => static fn (): Unregistered => new Unregistered(),
	]);

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			pcall(host.make)
			collectgarbage()
			return "SCRIPT CONTINUED probe=" .. probe
		LUA, '=outer');
		printf("billHostTime=%s: outer eval returned %s\n", var_export($billHostTime, true), $result[0]);
	} catch (Throwable $error) {
		printf("billHostTime=%s: outer eval threw %s\n", var_export($billHostTime, true), (new ReflectionClass($error))->getShortName());
	}

	printf("destructor's nested eval caught: %s\n", implode(', ', array_keys(Unregistered::$caught)) ?: 'nothing');
	/* Read without entering Lua: the uncollected __gc object could run its finaliser inside a check eval(). */
	try {
		printf("probe advanced to GRANTED: %s\n", $sandbox->getGlobal('probe') === 'GRANTED' ? 'yes' : 'no');
	} catch (Throwable $error) {
		printf("probe check threw %s\n", (new ReflectionClass($error))->getShortName());
	}
	$sandbox->close();
}
?>
--EXPECT--
billHostTime=false: outer eval threw ConversionError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
billHostTime=true: outer eval threw ConversionError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
