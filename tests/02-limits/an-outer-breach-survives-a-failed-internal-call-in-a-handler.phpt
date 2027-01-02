--TEST--
A failed internal call made from a handler during a breach leaves the breach, and its class, to the host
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

/**
 * A sandbox whose host library offers one operation (the one under test), a way to start
 * a breach and a counter of how often the script went on after it.
 *
 * @param array{0: string, 1: string} $case breach kind and operation
 */
function breached_sandbox(array $case, int &$continued, array &$seen, int $maxStringLength = 67108864): Sandbox
{
	[$breach, $operation] = $case;
	$sandbox = new Sandbox(new SandboxConfig(
		cacheCompiledChunks: true,
		capabilities: (new Capabilities())->with(require: true),
		limits: new Limits(
			memoryBytes: null,
			cpuSeconds: $breach === 'cpu' ? 0.3 : 20.0,
			wallClockSeconds: 30.0,
			maxCallDepth: 1000,
			maxStringLength: $maxStringLength,
		),
	));
	$sequence = 0;
	$sandbox->registerLibrary('h', [
		'op' => static function () use ($operation, $sandbox, &$sequence, &$seen): mixed {
			try {
				return match ($operation) {
					'wrapCallable()' => $sandbox->wrapCallable(static fn(): int => 1),
					'a cached eval()' => $sandbox->eval('return ' . ++$sequence)[0],
					'preloadModule()' => $sandbox->preloadModule('module' . ++$sequence, static fn(): int => 1),
					'a cached eval() of a long chunk' => $sandbox->eval("return '" . str_repeat('y', 600) . "'")[0],
				};
			} catch (Throwable $error) {
				$seen[(new ReflectionClass($error))->getShortName() . (str_contains($error->getMessage(), 'maxStringLength') ? ' naming the limit' : '')] = true;

				return null;
			}
		},
		'continued' => static function () use (&$continued): void {
			$continued++;
		},
		'breach' => static function () use ($breach, $sandbox): void {
			if ($breach === 'an interrupt') {
				$sandbox->interrupt();
			} elseif ($breach === 'a host exception') {
				throw new DomainException('outer');
			}
		},
	]);

	return $sandbox;
}

$cases = [];

foreach (['the CPU limit', 'an interrupt', 'a host exception'] as $breach) {
	foreach (['wrapCallable()', 'a cached eval()', 'preloadModule()'] as $operation) {
		$cases[] = [str_replace(['the CPU limit'], ['cpu'], $breach), $operation];
	}
}

// Part 1: a script recurses to the end of its stack with a <close> variable at each level, and
// at the bottom the breach starts. The handlers run during the unwind, on a stack with too
// little left for the internal protected call of the host operation, and the operation fails.
// The breach is the outer call's; the failure of the operation must not take it.
ini_set('fiber.stack_size', (2 * smallest_working_stack()) . 'k');

foreach ($cases as $case) {
	$fiber = new Fiber(static function () use ($case): string {
		$continued = 0;
		$seen = [];
		$sandbox = breached_sandbox($case, $continued, $seen);
		$code = 'local function descend() local guard <close> = setmetatable({}, {__close = function() h.op() end}) '
			. 'local ok = pcall(descend) if not ok then h.breach() while true do end end end '
			. 'pcall(descend) h.continued() return 1';

		try {
			(void) $sandbox->eval($code);
			$outcome = 'the script returned';
		} catch (Throwable $error) {
			$outcome = (new ReflectionClass($error))->getShortName();
		}

		return sprintf('%s, then %s', $outcome, $continued === 0 ? 'the script did not go on' : 'the script went on');
	});
	$fiber->start();

	[$breach, $operation] = $case;
	echo "$breach, $operation: ", $fiber->getReturn(), "\n";
}

// Part 2: the operation fails for the string limit, on a stack with room. A chunk whose cache key
// is longer than Limits::$maxStringLength is refused as the limit refuses it everywhere else.
ini_set('fiber.stack_size', '2M');
$continued = 0;
$seen = [];
$sandbox = breached_sandbox(['none', 'a cached eval() of a long chunk'], $continued, $seen, 400);
(void) $sandbox->eval('h.op() return 1');
echo 'a long chunk, no breach: ', implode(', ', array_keys($seen)), "\n";

foreach (['cpu', 'an interrupt', 'a host exception'] as $breach) {
	$continued = 0;
	$seen = [];
	$sandbox = breached_sandbox([$breach, 'a cached eval() of a long chunk'], $continued, $seen, 400);
	$code = 'local guard <close> = setmetatable({}, {__close = function() h.op() end}) '
		. 'h.breach() while true do end';

	try {
		(void) $sandbox->eval('local ok = pcall(function() ' . $code . ' end) h.continued() return 1');
		$outcome = 'the script returned';
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	echo "a long chunk, $breach: $outcome, then ", $continued === 0 ? 'the script did not go on' : 'the script went on', "\n";
}
?>
--EXPECT--
cpu, wrapCallable(): CpuLimitError, then the script did not go on
cpu, a cached eval(): CpuLimitError, then the script did not go on
cpu, preloadModule(): CpuLimitError, then the script did not go on
an interrupt, wrapCallable(): HostAbortError, then the script did not go on
an interrupt, a cached eval(): HostAbortError, then the script did not go on
an interrupt, preloadModule(): HostAbortError, then the script did not go on
a host exception, wrapCallable(): DomainException, then the script did not go on
a host exception, a cached eval(): DomainException, then the script did not go on
a host exception, preloadModule(): DomainException, then the script did not go on
a long chunk, no breach: RuntimeError naming the limit
a long chunk, cpu: CpuLimitError, then the script did not go on
a long chunk, an interrupt: HostAbortError, then the script did not go on
a long chunk, a host exception: DomainException, then the script did not go on
