--TEST--
When the error value of a host exception cannot be made, a fatal exception from its destructor ends the call and nothing stays pending
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Close to the C-call limit the step that makes the error value for a host
// exception can fail with "C stack overflow", and the script's pcall may catch
// that. The host's exception is then dropped by the extension, and its destructor
// throws. That second exception is a fatal one: the host receives it, and the
// script does not go on past it. Where nothing was thrown the script's next host
// calls must run, and eval() must return.
final class Throwing extends RuntimeError
{
	public static bool $armed = false;
	public static bool $threw = false;

	public function __destruct()
	{
		if (self::$armed) {
			self::$armed = false;
			self::$threw = true;
			throw new LogicException('from the destructor');
		}
	}
}

$completed = 0;
$threw = 0;
$skipped = 0;
$wentOn = 0;

for ($depth = 185; $depth <= 215; $depth++) {
	$calls = 0;
	Throwing::$threw = false;
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(cpuSeconds: 20.0, maxCallDepth: 1000),
	));
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never {
			Throwing::$armed = true;
			throw new Throwing('soft');
		},
		'note' => static function () use (&$calls): int {
			return ++$calls;
		},
	]);

	try {
		(void) $sandbox->eval(<<<LUA
			function dive(n)
				if n == 0 then
					local ok, err = pcall(host.fail)
					err = nil
					pcall(host.note)
					pcall(host.note)
					return
				end
				string.gsub("a", "a", function() dive(n - 1) end)
			end
			dive($depth)
			LUA);
		$completed++;

		if ($calls !== 2 && $calls !== 0) {
			$skipped++;
		}
	} catch (LogicException) {
		$threw++;
	} catch (Throwable) {
		// Refused by a limit of the interpreter before the callback ran.
	}

	if (Throwing::$threw && $calls !== 0) {
		$wentOn++;
	}

	Throwing::$armed = false;
	$sandbox->close();
}

printf("some run ended with the destructor's exception: %s\n", var_export($threw > 0, true));
printf("runs that went on past the destructor's exception: %d\n", $wentOn);
printf("runs whose later host calls were skipped: %d\n", $skipped);
printf("runs that completed: %s\n", var_export($completed > 0, true));

?>
--EXPECT--
some run ended with the destructor's exception: true
runs that went on past the destructor's exception: 0
runs whose later host calls were skipped: 0
runs that completed: true
