--TEST--
When a finaliser run in the window of a failed callback ends the call, the callback's exception is released exactly once and the host gets the breach
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A callback that fails with a RuntimeError opens the window for what the script dropped,
// and with the ledger near its limit the window collects in full, which runs a finaliser
// of the script. The callback's exception is set aside while that runs. A finaliser that is
// stopped by a limit, or raises a fatal, unwinds out of the collection: the exception must
// then be released once (by the settlement of the failed push, as for an error value), not
// kept until the request ends, and the host gets the breach's own class.

final class Counted extends RuntimeError
{
	public static int $destructed = 0;

	public function __destruct()
	{
		self::$destructed++;
	}
}

foreach (['a finaliser that loops' => 'while true do end', 'a finaliser that raises a fatal' => 'host.boom()'] as $title => $finaliser) {
	echo "-- $title\n";
	Counted::$destructed = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: 0.3, wallClockSeconds: 10.0, memoryBytes: 2 * 1024 * 1024),
	));
	$sandbox->registerLibrary('host', [
		'fail' => static fn() => throw new Counted('callback failed'),
		'boom' => static fn() => throw new LogicException('boom'),
	]);

	try {
		(void) $sandbox->eval(<<<LUA
			local mt = {__gc = function() $finaliser end}
			setmetatable({}, mt)
			KEEP = string.rep('k', 1900000)
			local ok, err = pcall(host.fail)
			return 'the script went on'
			LUA);
		echo "  the call finished\n";
	} catch (Throwable $thrown) {
		echo '  the host got ', $thrown::class, ': ', $thrown->getMessage(), "\n";
	}

	echo '  the callback\'s exception was destructed ', Counted::$destructed, " time(s) by the end of the call\n";

	try {
		$next = 'gives ' . json_encode($sandbox->eval('return 1'));
	} catch (Throwable $thrown) {
		$next = 'is refused with ' . $thrown::class;
	}

	echo '  the next call ', $next, "\n";

	$sandbox->close();
	echo '  and ', Counted::$destructed, " when the sandbox is closed\n";
}
?>
--EXPECT--
-- a finaliser that loops
  the host got DevelopGravity\LuaExt\Exception\CpuLimitError: The script exceeded its CPU limit and was stopped
  the callback's exception was destructed 1 time(s) by the end of the call
  the next call is refused with DevelopGravity\LuaExt\Exception\CpuLimitError
  and 1 when the sandbox is closed
-- a finaliser that raises a fatal
  the host got LogicException: boom
  the callback's exception was destructed 1 time(s) by the end of the call
  the next call gives [1]
  and 1 when the sandbox is closed
