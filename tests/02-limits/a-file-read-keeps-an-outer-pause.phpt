--TEST--
A crossing restores the pause state it found, including one the host callback inside it resumed
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

// With billHostTime on, only an explicit pauseTimers() un-bills a callable. The
// CPU limit is 0.2 s and each callable burns 0.3 s of CPU while paused, so the
// call returning normally proves the pause was still in force at the burn. The
// wall limit is far away so that it cannot be the one to fire on a slow
// machine.

function burnCpuSeconds(float $seconds): void
{
	$start = getrusage();
	$startMicroseconds = $start['ru_utime.tv_sec'] * 1000000 + $start['ru_utime.tv_usec']
		+ $start['ru_stime.tv_sec'] * 1000000 + $start['ru_stime.tv_usec'];

	do {
		$now = getrusage();
		$elapsedMicroseconds = $now['ru_utime.tv_sec'] * 1000000 + $now['ru_utime.tv_usec']
			+ $now['ru_stime.tv_sec'] * 1000000 + $now['ru_stime.tv_usec'] - $startMicroseconds;
	} while ($elapsedMicroseconds < $seconds * 1000000);
}

$attempt = static function (string $label, callable $run): void {
	try {
		$run();
		print "$label: returned normally\n";
	} catch (CpuLimitError) {
		print "$label: CpuLimitError\n";
	} catch (WallClockLimitError) {
		print "$label: WallClockLimitError\n";
	}
};

// 1. A callable pauses, then runs a LuaFunction that reads a file (a crossing
//    nested inside a paused frame), then burns CPU.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: new MemoryFileSystem(['/a' => 'hello']),
	limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 30.0, billHostTime: true),
));
[$reader] = $sandbox->eval('return function() local file = io.open("/a") local data = file:read("a") file:close() return data end');
$sandbox->registerLibrary('host', ['readThenBurn' => static function () use ($sandbox, $reader): int {
	$sandbox->pauseTimers();
	(void) $reader->call();
	burnCpuSeconds(0.3);

	return 1;
}]);
$attempt('file read inside a paused callable', static fn () => $sandbox->eval('return host.readThenBurn()'));
$sandbox->close();

// 2. A callable pauses, then makes the output callback run (a crossing that
//    finds both timers paused), and that callback resumes them. The crossing
//    puts the callable's pause back, so the burn afterwards is still unbilled.
$sandbox = null;
$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$sandbox): void {
		$sandbox->resumeTimers();
	},
	limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 30.0, billHostTime: true),
));
$sandbox->registerLibrary('host', ['flushThenBurn' => static function () use (&$sandbox): int {
	$sandbox->pauseTimers();
	(void) $sandbox->getOutput();
	burnCpuSeconds(0.3);

	return 1;
}]);
$attempt('output callback that resumes inside a paused callable', static fn () => $sandbox->eval('io.write("pending") return host.flushThenBurn()'));

// 3. After both, the next call is billed again: a loop trips the limit.
$sandbox->setLimits(new Limits(cpuSeconds: 0.2, wallClockSeconds: 30.0, billHostTime: true));
$attempt('script after the callable', static fn () => $sandbox->eval('local count = 0 while count < 1000000000 do count = count + 1 end return count'));
$sandbox->close();

?>
--EXPECT--
file read inside a paused callable: returned normally
output callback that resumes inside a paused callable: returned normally
script after the callable: CpuLimitError
