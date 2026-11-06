--TEST--
A host exception dropped after the callback returned cannot catch a finaliser's fatal in its destructor's nested eval()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

/* Sandbox::eval() below is the LuaExt sandbox entry point, not PHP's eval(). */

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class ReenteringException extends RuntimeError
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
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 10.0,
		wallClockSeconds: 20.0,
		memoryBytes: 8 * 1024 * 1024,
		billHostTime: $billHostTime,
	)));

	ReenteringException::$sandbox = $sandbox;
	ReenteringException::$caught = [];

	$sandbox->registerLibrary('host', [
		/* A message the memory budget cannot retain, so the object is dropped
		 * right after the callback frame closed instead of travelling with the
		 * error value. */
		'fail' => static function (): never {
			throw new ReenteringException(str_repeat('x', 16 * 1024 * 1024));
		},
	]);

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			local ok, err = pcall(host.fail)
			collectgarbage()
			return "SCRIPT CONTINUED probe=" .. probe .. " ok=" .. tostring(ok)
		LUA, '=outer');
		printf("billHostTime=%s: outer eval returned %s\n", var_export($billHostTime, true), $result[0]);
	} catch (Throwable $error) {
		printf("billHostTime=%s: outer eval threw %s\n", var_export($billHostTime, true), (new ReflectionClass($error))->getShortName());
	}

	printf("destructor's nested eval caught: %s\n", implode(', ', array_keys(ReenteringException::$caught)) ?: 'nothing');
	printf("probe advanced to GRANTED: %s\n", $sandbox->getGlobal('probe') === 'GRANTED' ? 'yes' : 'no');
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
