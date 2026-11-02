--TEST--
A finaliser that raises a fatal during the error value's allocation leaks no message copy
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
memory_limit=512M
zend.exception_ignore_args=0
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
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

	$sandbox->registerLibrary('host', [
		'fail' => static function (): never {
			throw new BlobException(str_repeat('m', MESSAGE_BYTES));
		},
		'finfatal' => static function (): never {
			throw new LogicException('from the finaliser');
		},
	]);

	$sandbox->setGlobal('POPULATION', 100000);
	$sandbox->setGlobal('ACTION', $finaliserAction);

	(void) $sandbox->eval(<<<'LUA'
		fin = 0
		armed = false
		local metatable = {}
		metatable.__gc = function()
			fin = fin + 1
			setmetatable({}, metatable)
			if armed then
				armed = false
				if ACTION == "host" then host.finfatal() else string.dump(print) end
			end
		end
		for i = 1, POPULATION do setmetatable({}, metatable) end
		function run(spend)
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

	for ($call = 0; $call < CALLS; $call++) {
		try {
			(void) $sandbox->call('run', 198 - ($call % 2));
		} catch (Throwable $exception) {
			$key = $exception::class;
			$classes[$key] = ($classes[$key] ?? 0) + 1;
			unset($exception);
		}
	}

	gc_collect_cycles();
	$growth = memory_get_usage() - $before;
	$sandbox->close();

	return [$growth, $classes];
}

foreach (['dump', 'host'] as $action) {
	[$growth, $classes] = measure($action);
	$total = array_sum($classes);
	$ownClass = $classes[BlobException::class] ?? 0;

	// The class delivered depends on which collector step the allocation lands
	// in, so the assertion is on what must hold in every case: a call always
	// fails, and the growth is bounded far below CALLS * MESSAGE_BYTES (60 MiB).
	printf("%s: every call failed: %s\n", $action, var_export($total === CALLS, true));
	printf("%s: the host's own class is delivered when no fatal outranks it: %s\n", $action, var_export($ownClass > 0 || $action === 'host', true));
	printf("%s: PHP memory growth under 8 MiB: %s\n", $action, var_export($growth < 8 * 1024 * 1024, true));
}

?>
--EXPECT--
dump: every call failed: true
dump: the host's own class is delivered when no fatal outranks it: true
dump: PHP memory growth under 8 MiB: true
host: every call failed: true
host: the host's own class is delivered when no fatal outranks it: true
host: PHP memory growth under 8 MiB: true
