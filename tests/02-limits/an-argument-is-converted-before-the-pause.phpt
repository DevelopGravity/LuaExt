--TEST--
Converting a callback's arguments is the script's time, however large they are, even though the call itself is unbilled
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] !== LimitSupport::Enforced) {
	echo "skip needs a CPU limit that is enforced to the budget, not degraded";
}
?>
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The crossing pauses the clocks after the arguments are converted, and the pause
 * closes the segment at a reading taken then. A reading from before the
 * conversion would leave the conversion out of what the script is billed, and a
 * script that passes a large table in a loop would spend several times its budget
 * in conversions the limit never saw.
 *
 * The callback does nothing, so nearly all of the process's CPU is the script's
 * and the conversion's, and the billed CPU must come to most of it.
 */

const BUDGET_SECONDS = 0.3;

function processCpuSeconds(): float
{
	$usage = getrusage();

	return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
		+ $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
}

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: BUDGET_SECONDS, wallClockSeconds: 50.0)));
$sandbox->registerLibrary('host', ['take' => static function (array $values): int {
	return count($values);
}]);

$before = processCpuSeconds();

try {
	(void) $sandbox->eval('local big = {} for i = 1, 100000 do big[i] = i end while true do host.take(big) end', '=convert');
	$outcome = 'completed';
} catch (CpuLimitError) {
	$outcome = 'CpuLimitError';
}

$spent = processCpuSeconds() - $before;
$billed = $sandbox->stats()->cpuSeconds;

printf(
	"%s, billed at least the budget: %s, billed most of the process's CPU: %s, process spent under 4x: %s\n",
	$outcome,
	$billed >= BUDGET_SECONDS ? 'yes' : sprintf('no (%.3f)', $billed),
	$billed >= $spent * 0.5 ? 'yes' : sprintf('no (%.3f of %.3f)', $billed, $spent),
	$spent <= BUDGET_SECONDS * 4 ? 'yes' : sprintf('no (%.3f)', $spent),
);

?>
--EXPECT--
CpuLimitError, billed at least the budget: yes, billed most of the process's CPU: yes, process spent under 4x: yes
