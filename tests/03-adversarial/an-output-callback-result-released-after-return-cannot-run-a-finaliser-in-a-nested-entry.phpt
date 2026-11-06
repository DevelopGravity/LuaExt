--TEST--
A finaliser's fatal latches on the outer call when a destructor released with an output callback's result makes a caught nested eval()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * Returned by the output callback, so it dies in the release of the callback's
 * result after the callback has returned. Its destructor re-enters the sandbox.
 */
final class Reentering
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

foreach ([false, true] as $billHostTime) {
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static fn (string $chunk, bool $isStderr): Reentering => new Reentering(),
		limits: new Limits(
			cpuSeconds: 10.0,
			wallClockSeconds: 20.0,
			memoryBytes: 8 * 1024 * 1024,
			billHostTime: $billHostTime,
		),
	));

	Reentering::$sandbox = $sandbox;
	Reentering::$caught = [];

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			print("a line the callback is owed")
			collectgarbage()
			return "SCRIPT CONTINUED probe=" .. probe
		LUA, '=outer');
		printf("billHostTime=%s: outer eval returned %s\n", var_export($billHostTime, true), $result[0]);
	} catch (Throwable $error) {
		printf("billHostTime=%s: outer eval threw %s\n", var_export($billHostTime, true), (new ReflectionClass($error))->getShortName());
	}

	printf("destructor's nested eval caught: %s\n", implode(', ', array_keys(Reentering::$caught)) ?: 'nothing');
	printf("probe advanced to GRANTED: %s\n", $sandbox->eval('return probe')[0] === 'GRANTED' ? 'yes' : 'no');
	$sandbox->close();
}
?>
--EXPECT--
billHostTime=false: outer eval threw FeatureNotGrantedError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
billHostTime=true: outer eval threw FeatureNotGrantedError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
