--TEST--
A conversion that finds too little C stack while a script runs is the script's catchable error, and too much depth is still fatal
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

use DevelopGravity\LuaExt\Exception\ConversionError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * The smallest Fiber stack, in KiB, on which PHP runs and a sandbox starts and answers; it
 * differs from build to build, so the size of this test is taken from it.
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

/** Nests PHP callbacks, one level (about half a KiB of C stack) at a time, then runs $action. */
function at_depth(int $levels, callable $action): mixed
{
	if ($levels === 0) {
		return $action();
	}

	return array_map(static fn(int $unused): mixed => at_depth($levels - 1, $action), [1])[0];
}

// A script recurses to the end of the stack and, at every level, hands the host a value and
// takes one back, under its own pcall. Wherever the line falls, the walk that finds too little
// stack is an error the script catches, whether it converts a table to PHP, a result to Lua or
// a nested sandbox's values; the host never sees a ConversionError for a flat table.
ini_set('fiber.stack_size', (2 * smallest_working_stack()) . 'k');
$offsets = 60;
$actions = [
	'a flat table to the host' => 'h.id({1})',
	'a table of two levels to the host' => 'h.id({{1}})',
	'an array back from the host' => 'h.array()',
	'a nested array back from the host' => 'h.nested()',
	'the values of a nested sandbox' => 'h.inner()',
];

foreach ($actions as $name => $action) {
	$fiber = new Fiber(static function () use ($action, $offsets): array {
		$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 60.0, maxCallDepth: 1000)));
		$inner = new Sandbox();
		$sandbox->registerLibrary('h', [
			'id' => static fn(mixed $value): mixed => $value,
			'array' => static fn(): array => [1],
			'nested' => static fn(): array => [[1]],
			'inner' => static fn(): int => $inner->eval('return {1}')[0][1],
		]);
		$code = 'local caught = 0 local function descend() if not pcall(function() ' . $action . ' end) then caught = caught + 1 end '
			. 'string.gsub("x", "x", descend) end pcall(descend) return caught';
		$outcomes = ['caught' => 0, 'escaped' => []];

		for ($offset = 0; $offset < $offsets; $offset++) {
			try {
				at_depth($offset, static fn(): array => $sandbox->eval($code));
				$outcomes['caught']++;
			} catch (Throwable $error) {
				$outcomes['escaped'][] = (new ReflectionClass($error))->getShortName();
			}
		}

		return $outcomes;
	});
	$fiber->start();
	$outcomes = $fiber->getReturn();

	echo $name, ': ', $outcomes['escaped'] === [] ? 'the script caught every one' : 'escaped: ' . implode(', ', array_unique($outcomes['escaped'])), "\n";
}

// Too much depth is the script's doing and stays the fatal ConversionError, on any stack.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(maxConversionDepth: 8)));
$sandbox->registerLibrary('h', ['id' => static fn(mixed $value): mixed => $value]);

try {
	(void) $sandbox->eval('local deep = {} local node = deep for _ = 1, 20 do node[1] = {} node = node[1] end return pcall(h.id, deep)');
	echo "too much depth: NOT FATAL\n";
} catch (ConversionError) {
	echo "too much depth: the fatal ConversionError\n";
}
?>
--EXPECT--
a flat table to the host: the script caught every one
a table of two levels to the host: the script caught every one
an array back from the host: the script caught every one
a nested array back from the host: the script caught every one
the values of a nested sandbox: the script caught every one
too much depth: the fatal ConversionError
