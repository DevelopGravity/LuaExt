--TEST--
A sandbox whose waiting finalisers hold its memory budget runs them at its next call and works again
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The finalisers of a script cannot run while a host callback is open, so a loop in one
// long callback that makes tables with finalisers can fill the budget with objects that
// wait for them. The call ends in MemoryLimitError, and without help every later call
// is refused before it starts: the finalisers need memory to run, and nothing is left.
// At the next call the waiting finalisers run first, inside that call's own limits,
// with the budget raised by a fixed reserve for that run alone.

const LIMIT = 2 * 1024 * 1024;

$build = static function (float $cpuSeconds = 30.0): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: $cpuSeconds, wallClockSeconds: 60.0, memoryBytes: LIMIT),
	));
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'fail' => static fn() => throw new RuntimeError('soft'),
	]);
	$sandbox->setGlobal('N', 100000);

	return $sandbox;
};

$attempt = static function (Sandbox $sandbox, string $script): string {
	try {
		(void) $sandbox->eval($script);

		return 'ended';
	} catch (MemoryLimitError) {
		return 'ended';
	}
};

// 1. Tables with a finaliser, in one long callback.
$sandbox = $build();
echo 'tables: ', $attempt($sandbox, 'local mt = {__gc = function() end} host.times(N, function() for i = 1, 20 do setmetatable({}, mt) end end)'), "\n";
echo '  a new call gives ', json_encode($sandbox->eval('return 1')), "\n";
echo '  a call that needs 100 KiB gives ', json_encode($sandbox->eval('return #string.rep("x", 100 * 1024)')), "\n";
$sandbox->close();

// 2. Errors the script caught, in one long callback.
$sandbox = $build();
echo 'caught errors: ', $attempt($sandbox, 'host.times(N, function() pcall(host.fail) end)'), "\n";
echo '  a new call gives ', json_encode($sandbox->eval('return 1')), "\n";
echo '  a call that needs 100 KiB gives ', json_encode($sandbox->eval('return #string.rep("x", 100 * 1024)')), "\n";
$sandbox->close();

// 3. Finalisers that try to keep what the reserve gives them. The budget later code sees
//    is the one the sandbox was built with: the ledger never stands above the limit by more
//    than the reserve, and a string of the limit's own size is refused.
$sandbox = $build();
echo 'finalisers that keep memory: ', $attempt($sandbox, 'kept = {} local mt = {__gc = function() kept[#kept + 1] = string.rep("k", 20000) end} host.times(N, function() for i = 1, 20 do setmetatable({}, mt) end end)'), "\n";
$worst = 0;

for ($call = 0; $call < 4; $call++) {
	try {
		(void) $sandbox->eval('return 1');
	} catch (MemoryLimitError) {
	}

	$worst = max($worst, $sandbox->stats()->memoryBytes);
}

echo '  the ledger stayed within the limit and the reserve: ', $worst <= LIMIT + 64 * 1024 ? 'yes' : "no ($worst)", "\n";

try {
	(void) $sandbox->eval('return #string.rep("z", 2 * 1024 * 1024)');
	echo "  a string of the limit's size was made\n";
} catch (MemoryLimitError) {
	echo "  a string of the limit's size is refused\n";
}

$sandbox->close();

// 4. A finaliser that loops is stopped by the call's own CPU limit, and the sandbox is
//    not left running it: the call ends, whatever the class of what it ends with.
$sandbox = $build(0.3);
$attempt($sandbox, 'local mt = {__gc = function() while true do end end} host.times(N, function() for i = 1, 20 do setmetatable({}, mt) end end)');
$stopped = 0;
$started = microtime(true);

for ($call = 0; $call < 3; $call++) {
	try {
		(void) $sandbox->eval('return 1');
	} catch (CpuLimitError) {
		$stopped++;
	} catch (MemoryLimitError) {
	}
}

echo 'a looping finaliser was stopped by the CPU limit: ', $stopped > 0 ? 'yes' : 'no', "\n";
echo 'and three calls took under ten seconds: ', microtime(true) - $started < 10 ? 'yes' : 'no', "\n";
$sandbox->close();
?>
--EXPECT--
tables: ended
  a new call gives [1]
  a call that needs 100 KiB gives [102400]
caught errors: ended
  a new call gives [1]
  a call that needs 100 KiB gives [102400]
finalisers that keep memory: ended
  the ledger stayed within the limit and the reserve: yes
  a string of the limit's size is refused
a looping finaliser was stopped by the CPU limit: yes
and three calls took under ten seconds: yes
