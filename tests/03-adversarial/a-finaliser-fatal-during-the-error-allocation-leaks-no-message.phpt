--TEST--
A finaliser that raises a fatal during the error value's allocation leaks no message copy
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
memory_limit=512M
zend.exception_ignore_args=0
--SKIPIF--
<?php
// Under memcheck this test's steered calls, each with a 1 MiB message, run
// 20-50x slower and land right at the 30 s CPU ceiling it must carry, so
// the valgrind leg's result would say more about the runner than the code. The
// ASan legs and the ordinary builds still run it.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: too slow under memcheck to finish inside its CPU ceiling";
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\FeatureNotGrantedError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// luaext_error_raise_from_exception() held a refcounted copy of the host
// exception's message across the userdata allocation. That allocation can run a
// collector step and a __gc finaliser; a finaliser that raises a fatal makes
// GCTM re-throw, which abandoned the frame with the copy unreleased: one message
// (1 MiB here) leaked per call, steerable by a script that spends the GC
// allowance so the error's own allocation is the one that triggers the step.

const CALLS = 60;
const MESSAGE_BYTES = 1024 * 1024;

final class BlobException extends InvalidArgumentException
{
}

function measure(string $finaliserAction): array
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(),
		limits: new Limits(cpuSeconds: 50.0, wallClockSeconds: 50.0, memoryBytes: 128 * 1024 * 1024),
	));

	$thrown = null;

	$sandbox->registerLibrary('host', [
		'fail' => static function () use (&$thrown): never {
			throw $thrown = new BlobException(str_repeat('m', MESSAGE_BYTES));
		},
		'finfatal' => static function (): never {
			throw new LogicException('from the finaliser');
		},
	]);

	$sandbox->setGlobal('POPULATION', 100000);
	$sandbox->setGlobal('ACTION', $finaliserAction);

	(void) $sandbox->eval(<<<'LUA'
		fin = 0
		hits = 0
		armed = false
		local metatable = {}
		metatable.__gc = function()
			fin = fin + 1
			setmetatable({}, metatable)
			if armed then
				armed = false
				hits = hits + 1
				if ACTION == "host" then host.finfatal() else string.dump(print) end
			end
		end
		for i = 1, POPULATION do setmetatable({}, metatable) end
		function run(spend)
			armed = false
			local before = fin
			local guard = 0
			repeat local t = {}; guard = guard + 1 until fin ~= before or guard > 1000000
			for i = 1, spend do local t = {} end
			armed = true
			host.fail()
		end
	LUA, '=setup');

	$before = memory_get_usage();
	$classes = [];
	$wrongWrapping = 0;

	for ($call = 0; $call < CALLS; $call++) {
		try {
			(void) $sandbox->call('run', 198 - ($call % 2));
		} catch (Throwable $exception) {
			$key = $exception::class;
			$classes[$key] = ($classes[$key] ?? 0) + 1;

			// A call whose error is not the host's own must be the fatal that
			// outranked it, wrapping the exception this very call threw.
			if (!$exception instanceof BlobException
				&& !($exception instanceof FeatureNotGrantedError && $exception->getPrevious() === $thrown)) {
				$wrongWrapping++;
			}
			unset($exception);
		}
	}

	gc_collect_cycles();
	$growth = memory_get_usage() - $before;
	$hits = $sandbox->eval('return hits')[0];
	$sandbox->close();

	return [$growth, $classes, $wrongWrapping, $hits];
}

foreach (['dump', 'host'] as $action) {
	[$growth, $classes, $wrongWrapping, $hits] = measure($action);
	$total = array_sum($classes);
	$ownClass = $classes[BlobException::class] ?? 0;
	$outranked = $classes[FeatureNotGrantedError::class] ?? 0;

	// The class delivered depends on which collector step the allocation lands
	// in, so the assertion is on what must hold in every case: a call always
	// fails, and the growth is bounded far below CALLS * MESSAGE_BYTES (60 MiB).
	printf("%s: every call failed: %s\n", $action, var_export($total === CALLS, true));
	// The window is only proven steered if a finaliser ran between arming and the error on every call.
	printf("%s: the armed finaliser ran in the steered window: %s\n", $action, var_export($hits === CALLS, true));
	if ($action === 'host') {
		printf("%s: the host's own class is delivered on every call: %s\n", $action, var_export($ownClass === CALLS, true));
	} else {
		printf("%s: the fatal outranked the host on some calls: %s\n", $action, var_export($outranked > 0, true));
		printf("%s: every other call is the host's own class, and each outranking fatal wraps that call's exception: %s\n", $action, var_export($wrongWrapping === 0 && $ownClass + $outranked === CALLS, true));
	}
	printf("%s: PHP memory growth under 8 MiB: %s\n", $action, var_export($growth < 8 * 1024 * 1024, true));
}

?>
--EXPECT--
dump: every call failed: true
dump: the armed finaliser ran in the steered window: true
dump: the fatal outranked the host on some calls: true
dump: every other call is the host's own class, and each outranking fatal wraps that call's exception: true
dump: PHP memory growth under 8 MiB: true
host: every call failed: true
host: the armed finaliser ran in the steered window: true
host: the host's own class is delivered on every call: true
host: PHP memory growth under 8 MiB: true
