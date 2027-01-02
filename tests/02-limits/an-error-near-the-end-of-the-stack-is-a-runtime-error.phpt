--TEST--
An error raised with little C stack left reaches the host as a RuntimeError at every depth, also through a callback
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (!class_exists(Fiber::class)) {
	die('skip Fibers are not available');
}
?>
--INI--
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A pattern that is too complex is raised at the bottom of its own deep recursion, so
// the handler that describes the error (the extension's own: the script installs none)
// starts with part of the stack gone. Wherever the line falls, what the host gets is the
// script's error, as a RuntimeError; where the handler could not run, the message says
// that too little C stack was left to describe it. Nothing is fatal, and the sandbox
// answers afterwards.
const DEPTHS = 231;

/**
 * The smallest Fiber stack, in KiB, on which PHP runs and a sandbox starts and answers. It
 * differs from build to build (an unoptimised or a sanitizing build has bigger frames, and
 * the margin the sandbox keeps grows with them), so the size of this test is taken from it.
 */
function smallest_working_stack(): int
{
	for ($kibibytes = 64; $kibibytes <= 4096; $kibibytes += 16) {
		ini_set('fiber.stack_size', $kibibytes . 'k');
		$probe = new Fiber(static fn(): array => (new Sandbox())->eval('return 1'));

		try {
			$probe->start();

			if ($probe->getReturn() === [1]) {
				return $kibibytes;
			}
		} catch (Throwable) {
			continue;
		}
	}

	throw new LogicException('no Fiber stack up to 4 MiB runs a sandbox');
}

// Twice the smallest, so that the line falls well inside the recursion.
ini_set('fiber.stack_size', (2 * smallest_working_stack()) . 'k');
$fiber = new Fiber(static function (): array {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: null, cpuSeconds: 60.0, wallClockSeconds: 100.0)));
	$sandbox->registerLibrary('h', ['call' => static fn(mixed $function): mixed => $function()]);
	(void) $sandbox->eval(<<<'LUA'
		local subject, pattern = ('a'):rep(400), ('(a-)'):rep(32) .. ('a-'):rep(130)
		function go(levels)
			if levels > 0 then string.gsub('x', 'x', function() go(levels - 1) end)
			else string.gsub(subject, pattern, '') end
		end
		LUA);

	$other = [];
	$escaped = [];
	$survived = 0;

	for ($depth = 0; $depth < DEPTHS; $depth++) {
		try {
			(void) $sandbox->eval("go($depth)");
			$other[] = "$depth: no error";
		} catch (RuntimeError) {
			// The answer wanted.
		} catch (Throwable $error) {
			$other[] = "$depth: " . $error::class;
		}

		try {
			$caught = $sandbox->eval("return (pcall(h.call, function() go($depth) end))")[0];
			$survived += $caught === false ? 1 : 0;
		} catch (Throwable $error) {
			$escaped[] = "$depth: " . $error::class;
		}
	}

	return [$other, $escaped, $survived, $sandbox->eval('return 1')];
});
$fiber->start();
[$other, $escaped, $survived, $afterwards] = $fiber->getReturn();

echo $other === [] ? 'direct: every depth ended in a RuntimeError' : 'direct: ' . implode(', ', $other), "\n";
echo $escaped === [] && $survived === DEPTHS ? 'through a callback: every depth was caught by the script' : 'through a callback: escaped ' . implode(', ', $escaped) . ", caught $survived", "\n";
echo json_encode($afterwards), "\n";
?>
--EXPECT--
direct: every depth ended in a RuntimeError
through a callback: every depth was caught by the script
[1]
