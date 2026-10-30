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
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The collector is stopped between calls, so a finaliser only ever runs inside
 * an armed window, where the limits can stop it. Before, the garbage a host
 * push or conversion allocated could trigger a collection that ran the trap
 * below with nothing armed, and the process hung.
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
		printf("%-24s NOT STOPPED\n", $label);
	} catch (CpuLimitError | WallClockLimitError) {
		printf("%-24s bounded, delivered\n", $label);
	}

	$sandbox->close();
}

?>
--EXPECT--
call, string argument    bounded, delivered
call, array argument     bounded, delivered
eval                     bounded, delivered
compile                  bounded, delivered
validate                 bounded, delivered
setGlobal                bounded, delivered
getGlobal                bounded, delivered
LuaFunction::call        bounded, delivered
registerLibrary          bounded, delivered
