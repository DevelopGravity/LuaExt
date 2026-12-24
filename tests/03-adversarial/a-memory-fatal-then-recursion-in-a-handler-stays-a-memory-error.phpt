--TEST--
A memory fatal followed by non-tail recursion in a handler surfaces as MemoryLimitError, and CPU-then-memory as CpuLimitError
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}

// Set by CI's valgrind leg only. The --INI-- ceiling is what ends this test if the
// limit under test ever stops working, and memcheck slows the healthy run until it
// reaches that same ceiling.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: too slow under memcheck to finish inside its CPU ceiling";
}
?>
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The sticky fatal latch (a breach stays fatal at every protected boundary) meets
 * the call-entry interrupt check, which stops non-tail recursion. A memory fatal
 * is in flight, and a handler then runs a recursion only the call-entry check
 * can stop: the host sees exactly one class, the first breach.
 * The mirror case (CPU first, then a memory refusal) must report CPU.
 *
 * Every case is repeated so a race between the two breaches would show.
 */

$fib = 'local function fib(n) if n < 2 then return n end return fib(n - 1) + fib(n - 2) end ';
$close = static fn (string $body): string => 'setmetatable({}, {__close = function() ' . $body . ' end})';
$grow = 'local big = string.rep("x", 64 * 1024 * 1024)';

$cases = [
	'close handler' => $fib . 'local guard <close> = ' . $close('fib(40)') . ' ' . $grow . ' return #big',
	'close under pcall' => $fib . 'return pcall(function() local guard <close> = ' . $close('fib(40)') . ' ' . $grow . ' end)',
	'pcall in the handler' => $fib . 'local ok = pcall(function() local guard <close> = ' . $close('pcall(fib, 40)') . ' ' . $grow . ' end) return "continued", ok',
	'finaliser' => $fib . 'setmetatable({}, {__gc = function() fib(40) end}) ' . $grow . ' return #big',
	'coroutine' => $fib . 'local run = coroutine.wrap(function() local guard <close> = ' . $close('fib(40)') . ' ' . $grow . ' end) return pcall(run)',
	'cpu then memory' => $fib . 'local guard <close> = ' . $close($grow) . ' return fib(40)',
];

foreach ($cases as $label => $code) {
	$classes = [];

	for ($attempt = 0; $attempt < 5; $attempt++) {
		$sandbox = new Sandbox(new SandboxConfig(
			limits: (new Limits())->with(memoryBytes: 8 * 1024 * 1024, cpuSeconds: 0.1, wallClockSeconds: 5.0),
		));

		try {
			$classes[] = 'returned ' . json_encode($sandbox->eval($code, '=attack'));
		} catch (Throwable $error) {
			$classes[] = substr($error::class, (int) strrpos($error::class, '\\') + 1) . ($error->getPrevious() === null ? '' : ' (previous set)');
		}

		$sandbox->close();
	}

	printf("%-22s => %s\n", $label, implode(', ', array_unique($classes)));
}

?>
--EXPECT--
close handler          => MemoryLimitError
close under pcall      => MemoryLimitError
pcall in the handler   => MemoryLimitError
finaliser              => MemoryLimitError
coroutine              => MemoryLimitError
cpu then memory        => CpuLimitError
