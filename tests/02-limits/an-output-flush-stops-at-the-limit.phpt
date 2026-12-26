--TEST--
One large write cut into tiny chunks stops calling the output callback once the CPU limit is reached
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/host-cpu-burner.inc';

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A single write of 9000 bytes with a one-byte chunk size is 9000 callbacks, all
// made from one flush inside one C call. Each burns 0.6 ms of CPU, billed to a
// 0.2 s limit, so the flush has to look at the limit between chunks.
const BYTES = 9000;

$callbacks = 0;
$burnMicroseconds = 600;
$received = '';
$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$callbacks, &$received, &$burnMicroseconds): void {
		$callbacks++;
		$received .= $chunk;
		burnCpuMicroseconds($burnMicroseconds);
	},
	outputChunkBytes: 1,
	limits: new Limits(cpuSeconds: 0.2, billHostTime: true),
));

try {
	(void) $sandbox->eval('io.write(string.rep("x", 9000)) return 1');
	print "RETURNED\n";
} catch (CpuLimitError) {
	print "CpuLimitError\n";
}

printf("fewer than half of the callbacks happened: %s\n", var_export($callbacks < BYTES / 2, true));

// What the callback was not given yet is still owed to it, in order, and comes
// out when the host asks for the output; the callback is cheap from here on.
$burnMicroseconds = 0;
$sandbox->setLimits(new Limits(cpuSeconds: null));
$sandbox->getOutput();
printf("every byte arrived in the end: %s\n", var_export($received === str_repeat('x', BYTES), true));

$sandbox->close();

?>
--EXPECT--
CpuLimitError
fewer than half of the callbacks happened: true
every byte arrived in the end: true
