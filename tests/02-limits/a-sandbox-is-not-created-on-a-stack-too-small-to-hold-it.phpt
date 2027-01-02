--TEST--
A sandbox is not created on a stack too small to hold it, and one that exists answers a call from there with a Lua error
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (!class_exists(Fiber::class)) {
	die('skip Fibers are not available');
}

ini_set('fiber.stack_size', '2M');

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Sandbox;

/**
 * What a Fiber of the given size does when it creates a sandbox and enters an existing one:
 * null when PHP itself cannot run on it (it raises its own error), else the two outcomes.
 *
 * @return null|array{string, string}
 */
function on_a_small_stack(Sandbox $existing, int $kibibytes): ?array
{
	ini_set('fiber.stack_size', $kibibytes . 'k');
	$fiber = new Fiber(static function () use ($existing): array {
		try {
			new Sandbox();
			$creation = 'created';
		} catch (ConfigurationError $error) {
			$creation = str_contains($error->getMessage(), 'C stack') ? 'refused, naming the C stack' : 'refused: ' . $error->getMessage();
		}

		try {
			(void) $existing->eval('return 1');
			$entry = 'entered';
		} catch (RuntimeError $error) {
			$entry = str_contains($error->getMessage(), 'C stack overflow') ? 'a Lua error' : 'a RuntimeError: ' . $error->getMessage();
		}

		return [$creation, $entry];
	});

	try {
		$fiber->start();
	} catch (Error) {
		return null; // PHP does not run on a stack this small
	}

	return $fiber->getReturn();
}

/** The smallest Fiber, in KiB, on which PHP runs and a sandbox is refused; null when there is none. */
function a_stack_that_is_too_small(Sandbox $existing): ?int
{
	for ($kibibytes = 32; $kibibytes <= 1024; $kibibytes += 16) {
		$outcome = on_a_small_stack($existing, $kibibytes);

		if ($outcome === null) {
			continue;
		}

		return $outcome[0] === 'created' ? null : $kibibytes;
	}

	return null;
}

if (a_stack_that_is_too_small(new Sandbox()) === null) {
	die('skip on this build PHP needs as much stack as a sandbox does, so no Fiber is small enough to refuse one and still run PHP');
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Sandbox;

/**
 * What a Fiber of the given size does when it creates a sandbox and enters an existing one:
 * null when PHP itself cannot run on it (it raises its own error), else the two outcomes.
 *
 * @return null|array{string, string}
 */
function on_a_small_stack(Sandbox $existing, int $kibibytes): ?array
{
	ini_set('fiber.stack_size', $kibibytes . 'k');
	$fiber = new Fiber(static function () use ($existing): array {
		try {
			new Sandbox();
			$creation = 'created';
		} catch (ConfigurationError $error) {
			$creation = str_contains($error->getMessage(), 'C stack') ? 'refused, naming the C stack' : 'refused: ' . $error->getMessage();
		}

		try {
			(void) $existing->eval('return 1');
			$entry = 'entered';
		} catch (RuntimeError $error) {
			$entry = str_contains($error->getMessage(), 'C stack overflow') ? 'a Lua error' : 'a RuntimeError: ' . $error->getMessage();
		}

		return [$creation, $entry];
	});

	try {
		$fiber->start();
	} catch (Error) {
		return null; // PHP does not run on a stack this small
	}

	return $fiber->getReturn();
}

/** The smallest Fiber, in KiB, on which PHP runs and a sandbox is refused; null when there is none. */
function a_stack_that_is_too_small(Sandbox $existing): ?int
{
	for ($kibibytes = 32; $kibibytes <= 1024; $kibibytes += 16) {
		$outcome = on_a_small_stack($existing, $kibibytes);

		if ($outcome === null) {
			continue;
		}

		return $outcome[0] === 'created' ? null : $kibibytes;
	}

	return null;
}

// The stack is one on which PHP runs but a sandbox does not fit: creating one names the C
// stack, entering one that exists ends in an ordinary Lua error, and that sandbox is whole
// afterwards.
ini_set('fiber.stack_size', '2M');
$existing = new Sandbox();
$kibibytes = a_stack_that_is_too_small($existing);
[$creation, $entry] = on_a_small_stack($existing, $kibibytes);

echo "creating a sandbox: $creation\n";
echo "entering a sandbox: $entry\n";
echo json_encode($existing->eval('return 1')), "\n";
?>
--EXPECT--
creating a sandbox: refused, naming the C stack
entering a sandbox: a Lua error
[1]
