--TEST--
A looping __gc finaliser cannot run while the host is working outside a timed window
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

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * Finalisers are deferred between calls (the collector itself keeps running),
 * so a finaliser only ever runs inside an armed window, where the limits can
 * stop it. The garbage a host push or conversion allocates can trigger a
 * collection, but a finaliser that collection reaches waits for the next armed
 * window, so the trap below never spins with nothing armed.
 *
 * The trap is installed once per sandbox, and each entry point gets its own
 * sandbox so a spent budget in one case cannot mask another. A regression
 * hangs inside the loop; the harness timeout is the net.
 */
const TRAP = 'armed = true
	setmetatable({}, {__gc = function() while armed do end end})
	function f(s) return #s end
	function g(t) return #t end';

$cases = [
	'call, string argument' => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->call('f', str_repeat('x', 256) . $i)],
	'call, array argument'  => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->call('g', [1, 2, 3, 'k' . $i => str_repeat('x', 256)])],
	'eval'                  => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->eval('return ' . $i)],
	'compile'               => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->compile('return ' . $i)],
	'validate'              => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->validate('return ' . $i)],
	'setGlobal'             => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->setGlobal('slot' . $i, str_repeat('x', 256))],
	'getGlobal'             => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->getGlobal('missing' . $i)],
	'LuaFunction::call'     => [2000, static fn (Sandbox $sandbox, int $i) => $sandbox->eval('return function(s) return #s end')[0]->call(str_repeat('x', 256) . $i)],
	'registerLibrary'       => [300, static fn (Sandbox $sandbox, int $i) => $sandbox->registerLibrary('lib' . $i, ['len' => 'strlen'])],
];

/*
 * Host work inside a callback that has paused the clocks (billHostTime is
 * false by default): in_lua is above zero there, so "outside a window" is not
 * enough. Nothing times that PHP, so the finaliser must wait for the window to
 * reopen. The trap spins only while armed, and the callback never lets go.
 */
$cases['paused callback, setGlobal'] = [1, static function (Sandbox $sandbox, int $i): mixed {
	$sandbox->registerLibrary('host', ['churn' => static function () use ($sandbox): int {
		for ($j = 0; $j < 20000; $j++) {
			$sandbox->setGlobal('slot' . $j, str_repeat('x', 256));
		}

		return 1;
	}]);

	return $sandbox->eval('return host.churn()');
}];
$cases['paused callback, getGlobal'] = [1, static function (Sandbox $sandbox, int $i): mixed {
	$sandbox->registerLibrary('host', ['churn' => static function () use ($sandbox): int {
		$sandbox->setGlobal('pad', str_repeat('x', 1 << 20));

		for ($j = 0; $j < 20000; $j++) {
			(void) $sandbox->getGlobal('missing' . $j);
		}

		return 1;
	}]);

	return $sandbox->eval('return host.churn()');
}];
$cases['paused callback, wrapCallable'] = [1, static function (Sandbox $sandbox, int $i): mixed {
	$sandbox->registerLibrary('host', ['churn' => static function () use ($sandbox): int {
		for ($j = 0; $j < 20000; $j++) {
			(void) $sandbox->wrapCallable(static fn (): int => 1);
		}

		return 1;
	}]);

	return $sandbox->eval('return host.churn()');
}];

foreach ($cases as $label => [$iterations, $operation]) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 0.2, wallClockSeconds: 0.5),
	));
	(void) $sandbox->eval(TRAP, '=trap');

	for ($i = 0; $i < $iterations; $i++) {
		try {
			(void) $operation($sandbox, $i);
		} catch (CpuLimitError | WallClockLimitError) {
			break; // the breach reached us through a window; also fine
		}
	}

	// Whatever the loop did, the finaliser is still bounded when it finally runs.
	try {
		(void) $sandbox->eval('collectgarbage() return 1', '=sweep');
		printf("%-30s NOT STOPPED\n", $label);
	} catch (CpuLimitError | WallClockLimitError) {
		printf("%-30s bounded, delivered\n", $label);
	}

	$sandbox->close();
}

?>
--EXPECT--
call, string argument          bounded, delivered
call, array argument           bounded, delivered
eval                           bounded, delivered
compile                        bounded, delivered
validate                       bounded, delivered
setGlobal                      bounded, delivered
getGlobal                      bounded, delivered
LuaFunction::call              bounded, delivered
registerLibrary                bounded, delivered
paused callback, setGlobal     bounded, delivered
paused callback, getGlobal     bounded, delivered
paused callback, wrapCallable  bounded, delivered
