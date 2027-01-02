--TEST--
A host method that finds too little C stack is not a memory error, directly or from a callback inside a script's pcall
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

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Counter
{
	#[LuaMethod]
	public function value(): int
	{
		return 1;
	}
}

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

function new_sandbox(): Sandbox
{
	return new Sandbox(new SandboxConfig(
		cacheCompiledChunks: true,
		capabilities: (new Capabilities())->with(require: true),
		limits: new Limits(memoryBytes: null, cpuSeconds: 30.0, wallClockSeconds: 60.0, maxCallDepth: 1000),
	));
}

// Part 1. Every public method that runs a protected call of its own, over the depths that
// leave less than the margin: whatever it finds, it is not the memory limit the script
// did not reach.
$methods = [
	'wrapCallable()' => static fn(Sandbox $sandbox): mixed => $sandbox->wrapCallable(static fn(): int => 1),
	'eval() with the chunk cache' => static fn(Sandbox $sandbox): mixed => $sandbox->eval('return 1'),
	'registerLibrary()' => static fn(Sandbox $sandbox): mixed => $sandbox->registerLibrary('lib', ['f' => static fn(): int => 1]),
	'registerObject()' => static fn(Sandbox $sandbox): mixed => $sandbox->registerObject('object', new Counter(), ['value']),
	'preloadModule()' => static fn(Sandbox $sandbox): mixed => $sandbox->preloadModule('module', static fn(): int => 1),
	'setGlobal()' => static fn(Sandbox $sandbox): mixed => $sandbox->setGlobal('a', [1, [2]]),
];

ini_set('fiber.stack_size', (2 * smallest_working_stack()) . 'k');
$fiber = new Fiber(static function () use ($methods): array {
	$deepest = 0;

	for ($levels = 64;; $levels += 64) {
		try {
			at_depth($levels, static fn(): int => 1);
			$deepest = $levels;
		} catch (Error) {
			break; // PHP's own limit
		}
	}

	$wrong = [];

	foreach ($methods as $name => $method) {
		for ($levels = $deepest + 64; $levels >= max(0, $deepest - 400); $levels--) {
			$sandbox = new_sandbox();

			try {
				at_depth($levels, static fn(): mixed => $method($sandbox));
			} catch (MemoryLimitError) {
				$wrong[$name] = ($wrong[$name] ?? 0) + 1;
			} catch (Throwable) {
				// An answer: PHP's own limit, an ordinary refusal.
			}

			$sandbox->close();
		}
	}

	return $wrong;
});
$fiber->start();
$wrong = $fiber->getReturn();

foreach (array_keys($methods) as $name) {
	echo $name, ': ', isset($wrong[$name]) ? "MemoryLimitError at {$wrong[$name]} depths" : 'never a MemoryLimitError', "\n";
}

// Part 2. The same from a host callback inside a script that recurses to the end of its stack
// and catches what a call raises: nothing gets past the script's pcall.
foreach (['wrapCallable()' => false, 'eval() with the chunk cache' => true] as $name => $cached) {
	$fiber = new Fiber(static function () use ($cached): array {
		$sandbox = new_sandbox();
		$sandbox->registerLibrary('h', [
			'call' => static fn(mixed $function): mixed => $function(),
			'wrap' => static fn(): mixed => $cached ? $sandbox->eval('return 1')[0] : $sandbox->wrapCallable(static fn(): int => 1),
		]);
		$code = 'local depth = 0 local function descend() depth = depth + 1 pcall(h.wrap) pcall(h.call, descend) end descend() return depth';
		$escaped = [];

		for ($offset = 0; $offset < 40; $offset++) {
			try {
				at_depth($offset, static fn(): array => $sandbox->eval($code));
			} catch (Throwable $error) {
				$escaped[] = (new ReflectionClass($error))->getShortName();
			}
		}

		return $escaped;
	});
	$fiber->start();
	$escaped = $fiber->getReturn();

	echo 'from a callback, ', $name, ': ', $escaped === [] ? 'the script caught every one' : 'escaped: ' . implode(', ', array_unique($escaped)), "\n";
}
?>
--EXPECT--
wrapCallable(): never a MemoryLimitError
eval() with the chunk cache: never a MemoryLimitError
registerLibrary(): never a MemoryLimitError
registerObject(): never a MemoryLimitError
preloadModule(): never a MemoryLimitError
setGlobal(): never a MemoryLimitError
from a callback, wrapCallable(): the script caught every one
from a callback, eval() with the chunk cache: the script caught every one
