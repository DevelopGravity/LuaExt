--TEST--
A degraded host exception's destructors run inside the raise: a fatal exception one of them throws ends the call, and nothing stays pending or pins memory
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
memory_limit=128M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A message larger than the whole budget forces the degrade path, which drops
// the exception object. A destructor that throws -- on the exception itself,
// on its previous chain, or on an object held in a property -- ends the call
// with its exception when that is a fatal one, and the script does not go on.
// The next call works: nothing stays pending.

final class Noisy extends RuntimeError
{
	public function __destruct()
	{
		echo "destructor\n";
		throw new LogicException('from destructor');
	}
}

final class NoisyPrevious extends Exception
{
	public function __destruct()
	{
		echo "previous destructor\n";
		throw new LogicException('from previous destructor');
	}
}

final class NoisyHeld
{
	public function __destruct()
	{
		echo "held destructor\n";
		throw new LogicException('from held destructor');
	}
}

final class WithProperty extends RuntimeError
{
	public $held;
}

final class Quiet extends RuntimeError
{
	public function __destruct()
	{
	}
}

$big = str_repeat('z', 5 * 1024 * 1024);

foreach (['self', 'previous', 'property'] as $mode) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
	$sandbox->registerLibrary('host', [
		'fail' => static function () use ($big, $mode): never {
			if ($mode === 'self') {
				throw new Noisy($big);
			}

			if ($mode === 'previous') {
				throw new RuntimeError($big, 0, new NoisyPrevious('p'));
			}

			$exception = new WithProperty($big);
			$exception->held = new NoisyHeld();

			throw $exception;
		},
		'ok' => static function (): int {
			echo "ok ran\n";

			return 7;
		},
	]);

	echo "== $mode\n";

	try {
		var_dump($sandbox->eval('local caught = pcall(host.fail) return host.ok()', '=noisy')[0]);
	} catch (Throwable $thrown) {
		echo get_class($thrown), ': ', $thrown->getMessage(), "\n";
	}

	var_dump($sandbox->eval('return 1')[0]);
}

// Many dropped raises of a destructor-bearing class must not pin their
// messages until the eval returns.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'fail' => static function (): never {
		throw new Quiet(str_repeat('r', 1048576));
	},
]);

memory_reset_peak_usage();
$before = memory_get_usage();
$result = $sandbox->eval(
	'local kept = {} for i = 1, 10 do local ok, err = pcall(host.fail) kept[i] = err end '
	. 'for i = 1, 2000 do pcall(host.fail) end return #kept',
	'=pin',
);
var_dump($result[0]);
var_dump((memory_get_peak_usage() - $before) < 48 * 1024 * 1024);

?>
--EXPECT--
== self
destructor
LogicException: from destructor
int(1)
== previous
previous destructor
LogicException: from previous destructor
int(1)
== property
held destructor
LogicException: from held destructor
int(1)
int(10)
bool(true)
