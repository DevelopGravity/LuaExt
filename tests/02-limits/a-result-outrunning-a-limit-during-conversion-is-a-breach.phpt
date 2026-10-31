--TEST--
A large result that outruns the CPU or wall-clock limit during conversion is a breach, not a result
--EXTENSIONS--
luaext
--INI--
memory_limit=-1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConversionError;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The attack shape: a script builds a result whose host-side conversion is
// vastly larger than the script's own work (2^20 leaves from twenty doublings),
// returns it, and relies on the host walking it with no limit watching. The
// result is built with the limits relaxed, then the budget is tightened to just
// above what has been spent so the call's own work fits and only the
// conversion can overrun it.
//
// Whether the strided check inside the walk or the closing check after it
// catches the breach does not matter: the host must see the limit error and no
// result. When the walk itself was aborted the ConversionError rides along as
// the previous exception; that is printed rather than asserted, because a walk
// that finished just as the budget ran out has none.

function exerciseBreach(string $limitName): void
{
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(memoryBytes: 1024 * 1024 * 1024, cpuSeconds: 60.0, wallClockSeconds: 120.0),
	));

	(void) $sandbox->eval('local t = {} for i = 1, 20 do t = {t, t} end T = t function f() return T end', '=build');

	$stats = $sandbox->stats();
	$tight = match ($limitName) {
		'cpu' => $sandbox->limits()->with(cpuSeconds: $stats->cpuSeconds + 0.01),
		'wall' => $sandbox->limits()->with(wallClockSeconds: $stats->wallClockSeconds + 0.01),
	};
	$sandbox->setLimits($tight);

	$result = null;

	try {
		$result = $sandbox->call('f');
		echo "$limitName: returned a result\n";
	} catch (CpuLimitError | WallClockLimitError $error) {
		echo "$limitName: ", $error::class, "\n";
		$previous = $error->getPrevious();
		echo "$limitName: previous is ", ($previous === null || $previous instanceof ConversionError) ? 'ok' : $previous::class, "\n";
	}

	var_dump($result === null);

	// The sandbox is still usable under fresh limits.
	$sandbox->setLimits($sandbox->limits()->with(cpuSeconds: 60.0, wallClockSeconds: 120.0));
	var_dump($sandbox->eval('return 1 + 1', '=after')[0]);

	$sandbox->close();
}

exerciseBreach('cpu');
exerciseBreach('wall');

?>
--EXPECT--
cpu: DevelopGravity\LuaExt\Exception\CpuLimitError
cpu: previous is ok
bool(true)
int(2)
wall: DevelopGravity\LuaExt\Exception\WallClockLimitError
wall: previous is ok
bool(true)
int(2)
