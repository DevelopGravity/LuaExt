--TEST--
A conversion refused for memory is reported as itself when the CPU budget runs out during that conversion
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
memory_limit=1G
--FILE--
<?php
declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Shaped so the race is not one: the result is a dozen references to one 32 MB
// string, so the conversion copies a string per element (far fewer elements than
// the strided interrupt check counts) until the sandbox's memory limit refuses
// one. The script stops spinning a little before its 0.2 s CPU budget, so the
// budget runs out DURING the conversion, and the end-of-call check finds it
// expired right after the refusal. The refusal is the first breach detected, so
// it is the class the host must see, with nothing chained.
//
// "A little" is half of what the refused conversion costs on this machine,
// measured first: the budget must outlast everything between the spin and the
// start of the conversion, and run out before the conversion ends, and a fixed
// gap does one of those on a fast machine or the other on a slow, loaded one.
// If the budget were already gone when the conversion began, the CPU limit
// really would be the first breach and the host would rightly see it.
//
// os.clock() is the call's billed CPU -- the quantity the limit enforces -- so
// the spin targets it absolutely. The 32 MB string is built by the host before
// the call: string.rep checks for interrupts as it copies, and on a slow build
// (a sanitizer, a busy CI runner) building it inside the call spent the whole
// budget before the spin, so the limit fired there instead of in the conversion.
function process_cpu_seconds(): float
{
	$usage = getrusage();

	return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
		+ $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
}

$text = str_repeat('x', 32 << 20);
$fill = 'local result = {}
	for i = 1, 12 do result[i] = text end';

$probe = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 200 << 20, cpuSeconds: 20.0, wallClockSeconds: 20.0)));
$probe->setGlobal('text', $text);
$before = process_cpu_seconds();
try {
	(void)$probe->eval($fill . ' return result');
} catch (Throwable) {
}
$conversion = process_cpu_seconds() - $before;
$probe->close();
$headroom = max(0.002, $conversion / 2);
$script = $fill . sprintf(' while os.clock() < 0.2 - %.6f do end return result', $headroom);

// A run that ends in a CpuLimitError with nothing chained says nothing about the
// defect: the budget was already gone when the conversion began, so the CPU limit
// really was the first breach. (The defect looks different: that error with the
// refusal chained as its previous.) Such a run is repeated, ten attempts in all
// across the five runs, so a stall of this process on a loaded machine does not
// fail the test while a defect, which never ends in that shape, still does.
$attempts = 0;

for ($run = 1; $run <= 5; $run++) {
	do {
		$attempts++;
		$budgetGoneEarly = false;
		$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 200 << 20, cpuSeconds: 0.2, wallClockSeconds: 20.0)));
		$sandbox->setGlobal('text', $text);
		try {
			(void)$sandbox->eval($script);
			$line = "run $run: RETURNED\n";
		} catch (Throwable $error) {
			$previous = $error->getPrevious();
			$line = sprintf("run %d: %s previous=%s\n", $run, $error::class, $previous === null ? 'null' : $previous::class);
			$budgetGoneEarly = $error instanceof CpuLimitError && $previous === null;
		}
		$sandbox->close();
	} while ($budgetGoneEarly && $attempts < 10);

	echo $line;
}
?>
--EXPECT--
run 1: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 2: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 3: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 4: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 5: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
