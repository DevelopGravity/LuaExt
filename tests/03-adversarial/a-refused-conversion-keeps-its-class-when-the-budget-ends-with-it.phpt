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

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Shaped so the race is not one: the result is a dozen references to one 32 MB
// string, so the conversion copies a string per element (tens of milliseconds,
// far fewer elements than the strided interrupt check counts) until the sandbox's
// memory limit refuses one. The script stops spinning 5 ms before its 0.2 s CPU
// budget, so the budget always runs out DURING the conversion, and the end-of-call
// check finds it expired right after the refusal. The refusal is the first breach
// detected, so it is the class the host must see, with nothing chained.
//
// os.clock() is the call's billed CPU -- the quantity the limit enforces -- so
// the spin targets it absolutely. The 32 MB string is built by the host before
// the call: string.rep checks for interrupts as it copies, and on a slow build
// (a sanitizer, a busy CI runner) building it inside the call spent the whole
// budget before the spin, so the limit fired there instead of in the conversion.
$text = str_repeat('x', 32 << 20);
$script = 'local result = {}
	for i = 1, 12 do result[i] = text end
	while os.clock() < 0.2 - 0.005 do end
	return result';

for ($run = 1; $run <= 5; $run++) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 200 << 20, cpuSeconds: 0.2, wallClockSeconds: 20.0)));
	$sandbox->setGlobal('text', $text);
	try {
		(void)$sandbox->eval($script);
		echo "run $run: RETURNED\n";
	} catch (Throwable $error) {
		$previous = $error->getPrevious();
		printf("run %d: %s previous=%s\n", $run, $error::class, $previous === null ? 'null' : $previous::class);
	}
	$sandbox->close();
}
?>
--EXPECT--
run 1: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 2: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 3: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 4: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
run 5: DevelopGravity\LuaExt\Exception\MemoryLimitError previous=null
