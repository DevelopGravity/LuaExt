--TEST--
An io.write with thousands of arguments stops at the CPU limit instead of calling the output callback for every one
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

// Every "\n" argument completes a line and so is one callback, burning 0.6 ms
// of CPU, billed to the limit. 9000 of them against a 0.2 s limit: the loop has to look at the
// limit after each argument.
const ARGUMENTS = 9000;

// io.write and the stream objects' :write share the loop.
foreach (['io.write' => 'io.write', 'io.stdout:write' => 'io.stdout:write'] as $label => $writer) {
	$callbacks = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr) use (&$callbacks): void {
			$callbacks++;
			burnCpuMicroseconds(600);
		},
		limits: new Limits(cpuSeconds: 0.2, billHostTime: true),
	));

	try {
		(void) $sandbox->eval(<<<LUA
			local arguments = {}
			for i = 1, 9000 do arguments[i] = "\\n" end
			{$writer}(table.unpack(arguments))
			return 1
		LUA);
		print "$label: RETURNED\n";
	} catch (CpuLimitError) {
		print "$label: CpuLimitError\n";
	}

	printf("%s: fewer than half of the callbacks happened: %s\n", $label,
		var_export($callbacks < ARGUMENTS / 2, true));

	$sandbox->close();
}

?>
--EXPECT--
io.write: CpuLimitError
io.write: fewer than half of the callbacks happened: true
io.stdout:write: CpuLimitError
io.stdout:write: fewer than half of the callbacks happened: true
