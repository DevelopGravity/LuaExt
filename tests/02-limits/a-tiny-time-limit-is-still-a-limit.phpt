--TEST--
A positive time limit below a nanosecond is held as a limit, never as no limit
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Time limits are held in whole nanoseconds, and zero means "no ceiling". A
// positive request that truncates to zero must stay a ceiling, however small.

const LOOP = 'local total = 0 for i = 1, 3e7 do total = total + i end return total';

$tinyValues = [1e-10, 9.9e-10, 1e-300, PHP_FLOAT_MIN, 4.9e-324];

/** Run the bounded loop and name how it ended. */
function outcome(Sandbox $sandbox): string
{
	try {
		(void) $sandbox->eval(LOOP);

		return 'finished';
	} catch (CpuLimitError) {
		return 'CpuLimitError';
	} catch (WallClockLimitError) {
		return 'WallClockLimitError';
	}
}

function limitsFor(string $field, ?float $seconds): Limits
{
	return $field === 'cpuSeconds'
		? new Limits(cpuSeconds: $seconds, wallClockSeconds: 30.0)
		: new Limits(cpuSeconds: 30.0, wallClockSeconds: $seconds);
}

foreach (['cpuSeconds', 'wallClockSeconds'] as $field) {
	foreach ($tinyValues as $seconds) {
		$label = sprintf('%s %s', $field, var_export($seconds, true));

		$constructed = new Sandbox(new SandboxConfig(limits: limitsFor($field, $seconds)));
		printf("%s at construction: %s, limits() %s\n", $label, outcome($constructed),
			$constructed->limits()->$field === null ? 'null' : 'set');

		$changed = new Sandbox(new SandboxConfig(limits: limitsFor($field, 20.0)));
		$changed->setLimits(limitsFor($field, $seconds));
		printf("%s through setLimits(): %s, limits() %s\n", $label, outcome($changed),
			$changed->limits()->$field === null ? 'null' : 'set');
	}
}

// Zero and null still mean no limit.
foreach (['cpuSeconds', 'wallClockSeconds'] as $field) {
	foreach ([0.0, null] as $seconds) {
		$other = $field === 'cpuSeconds' ? 'wallClockSeconds' : 'cpuSeconds';
		$limits = new Limits(...[$field => $seconds, $other => 30.0]);
		$sandbox = new Sandbox(new SandboxConfig(limits: $limits));
		printf("%s %s: limits() %s\n", $field, var_export($seconds, true),
			$sandbox->limits()->$field === null ? 'null' : 'set');
	}
}

// A derived Limits keeps the value instead of turning it into null.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 1e-10, wallClockSeconds: 30.0)));
$derived = $sandbox->limits()->with(wallClockSeconds: 25.0);
var_dump($derived->cpuSeconds !== null && $derived->cpuSeconds > 0.0);
var_dump($derived->wallClockSeconds);
$sandbox->setLimits($derived);
var_dump($sandbox->limits()->cpuSeconds !== null);
var_dump(outcome($sandbox));
?>
--EXPECT--
cpuSeconds 1.0E-10 at construction: CpuLimitError, limits() set
cpuSeconds 1.0E-10 through setLimits(): CpuLimitError, limits() set
cpuSeconds 9.9E-10 at construction: CpuLimitError, limits() set
cpuSeconds 9.9E-10 through setLimits(): CpuLimitError, limits() set
cpuSeconds 1.0E-300 at construction: CpuLimitError, limits() set
cpuSeconds 1.0E-300 through setLimits(): CpuLimitError, limits() set
cpuSeconds 2.2250738585072014E-308 at construction: CpuLimitError, limits() set
cpuSeconds 2.2250738585072014E-308 through setLimits(): CpuLimitError, limits() set
cpuSeconds 5.0E-324 at construction: CpuLimitError, limits() set
cpuSeconds 5.0E-324 through setLimits(): CpuLimitError, limits() set
wallClockSeconds 1.0E-10 at construction: WallClockLimitError, limits() set
wallClockSeconds 1.0E-10 through setLimits(): WallClockLimitError, limits() set
wallClockSeconds 9.9E-10 at construction: WallClockLimitError, limits() set
wallClockSeconds 9.9E-10 through setLimits(): WallClockLimitError, limits() set
wallClockSeconds 1.0E-300 at construction: WallClockLimitError, limits() set
wallClockSeconds 1.0E-300 through setLimits(): WallClockLimitError, limits() set
wallClockSeconds 2.2250738585072014E-308 at construction: WallClockLimitError, limits() set
wallClockSeconds 2.2250738585072014E-308 through setLimits(): WallClockLimitError, limits() set
wallClockSeconds 5.0E-324 at construction: WallClockLimitError, limits() set
wallClockSeconds 5.0E-324 through setLimits(): WallClockLimitError, limits() set
cpuSeconds 0.0: limits() null
cpuSeconds NULL: limits() null
wallClockSeconds 0.0: limits() null
wallClockSeconds NULL: limits() null
bool(true)
float(25)
bool(true)
string(13) "CpuLimitError"
