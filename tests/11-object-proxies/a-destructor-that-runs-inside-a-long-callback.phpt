--TEST--
A PHP destructor runs when a Lua function a host callback called returns to it, and the callback keeps what it runs on
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host callback that calls back into Lua many times (array_map, a sort with a Lua
// comparator, an event loop) is one long callback: the window at its own return comes
// too late for what the script drops meanwhile. The objects it dropped are released
// when each of those nested calls returns to the callback. What the callback and the
// frames above it are running on stays alive by their own references, also when a
// script that may rewrite finalisers releases them by hand during the call.

$events = [];

final class Thrower
{
	public function __destruct()
	{
		$GLOBALS['events'][] = 'Thrower destructs and throws';

		throw new RuntimeError('soft from destructor');
	}

	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}
}

final class Caller
{
	public static Sandbox $sandbox;

	public function __destruct()
	{
		$GLOBALS['events'][] = 'Caller destructs, its sandbox call gives ' . json_encode(self::$sandbox->eval('return 5'));
	}

	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}
}

final class Receiver
{
	public int $value = 5;

	public function __destruct()
	{
		$GLOBALS['events'][] = 'Receiver destructs';
	}

	#[LuaMethod]
	public function run(mixed $callback): int
	{
		$GLOBALS['events'][] = 'run starts';
		(void) $callback();
		$GLOBALS['events'][] = 'run ends and still reads its own value ' . $this->value;

		return $this->value;
	}
}

final class Worker
{
	public ?LuaFunction $finalise = null;

	public int $value = 7;

	public function __destruct()
	{
		$GLOBALS['events'][] = 'Worker destructs';
	}

	public function go(): int
	{
		$GLOBALS['events'][] = 'go starts';
		(void) $this->finalise?->call();
		$GLOBALS['events'][] = 'go ends and still reads its own value ' . $this->value;

		return $this->value;
	}
}

$build = static function (bool $trusted, bool $billHostTime = false): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true, debugMutate: $trusted, debugIntrospect: $trusted),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, billHostTime: $billHostTime),
	));
	Caller::$sandbox = $sandbox;
	$sandbox->registerClass(Thrower::class);
	$sandbox->registerClass(Caller::class);
	$sandbox->registerClass(Receiver::class);
	$sandbox->registerLibrary('host', [
		'makeThrower' => static fn(): Thrower => new Thrower(),
		'makeCaller' => static fn(): Caller => new Caller(),
		'makeReceiver' => static fn(): Receiver => new Receiver(),
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				try {
					(void) $callback();
					$GLOBALS['events'][] = 'the nested call returned';
				} catch (Throwable $error) {
					$previous = $error->getPrevious();
					$GLOBALS['events'][] = 'the callback caught ' . $error::class . ': ' . $error->getMessage()
						. ($previous === null ? '' : ' (previous ' . $previous::class . ': ' . $previous->getMessage() . ')');
				}
			}
		},
		'sleep' => static function (): void {
			usleep(1);
		},
	]);

	return $sandbox;
};

$show = static function (string $title) use (&$events): void {
	echo $title, ":\n  ", implode("\n  ", $events), "\n";
	$events = [];
};

// 1. A destructor that throws a RuntimeError: the nested call that returned throws it,
//    and the callback catches it from $callback().
$sandbox = $build(false);
(void) $sandbox->eval('host.times(1, function() local o = host.makeThrower() o = nil collectgarbage() collectgarbage() return 1 end)');
$show('a destructor throws');

// 2. The nested call failed itself: its exception stays on top, the destructor's is chained under it.
(void) $sandbox->eval('host.times(1, function() local o = host.makeThrower() o = nil collectgarbage() collectgarbage() error("lua failed") end)');
$show('the nested call failed too');

// 3. A destructor that calls the sandbox: a nested call like any other, answered at once.
(void) $sandbox->eval('host.times(1, function() local o = host.makeCaller() o = nil collectgarbage() collectgarbage() return 1 end)');
$show('a destructor calls the sandbox');
$sandbox->close();

// 4. A destructor that makes the sandbox run is not billed to the script's time when host
//    time is not billed: five of 500 ms each stay inside a limit of two seconds.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true),
	limits: new Limits(cpuSeconds: 2.0, wallClockSeconds: 2.0),
));
final class Slow
{
	public function __destruct()
	{
		usleep(500_000);
		$GLOBALS['events'][] = 'Slow destructs';
	}

	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}
}
$ranInsideTheCallback = 0;
$sandbox->registerClass(Slow::class);
$sandbox->registerLibrary('host', [
	'make' => static fn(): Slow => new Slow(),
	'call' => static function (mixed $callback) use (&$ranInsideTheCallback): void {
		(void) $callback();
		$ranInsideTheCallback = count($GLOBALS['events']);
	},
]);

try {
	(void) $sandbox->eval('host.call(function() for i = 1, 5 do local o = host.make() end collectgarbage() collectgarbage() end)');
	echo "slow destructors: returned, ", $ranInsideTheCallback, " had run when the nested call returned\n";
} catch (Throwable $error) {
	echo "slow destructors: ", $error::class, "\n";
}
$events = [];
$sandbox->close();

// 5. A script that releases, by hand, the proxy whose method is running: the method goes
//    on with its own receiver, which is released when it returns.
$sandbox = $build(true);
(void) $sandbox->eval(<<<'LUA'
	local receiver = host.makeReceiver()
	local metatable = debug.getmetatable(receiver)
	receiver:run(function() metatable.__gc(receiver) end)
	LUA);
$show('the receiver of the running method is released by hand');

// 6. A script that releases, by hand, the callable that is running, and the object that
//    callable is bound to.
$worker = new Worker();
$sandbox->registerLibrary('hostwork', ['go' => [$worker, 'go']]);
$worker->finalise = $sandbox->eval(<<<'LUA'
	local registry = debug.getregistry()
	local originals, saved = {}, {}

	for _, metatable in next, registry do
		if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then
			originals[metatable] = metatable.__gc
			metatable.__gc = function(box) saved[#saved + 1] = box end
		end
	end

	do
		local fn = hostwork.go
		hostwork.go = nil
		setmetatable({ fn = fn }, { __gc = function(holder) kept = holder.fn end })
	end

	collectgarbage() collectgarbage()

	return function()
		for _, box in ipairs(saved) do
			local original = originals[debug.getmetatable(box)]
			if original then original(box) original(box) end
		end
	end
	LUA)[0];
unset($worker);
var_dump($sandbox->eval('return kept()')[0]);
$show('the callable that is running is released by hand');
var_dump($sandbox->eval('return 1 + 1')[0]);
$sandbox->close();
?>
--EXPECT--
a destructor throws:
  Thrower destructs and throws
  the callback caught DevelopGravity\LuaExt\Exception\RuntimeError: soft from destructor
the nested call failed too:
  Thrower destructs and throws
  the callback caught DevelopGravity\LuaExt\Exception\RuntimeError: (eval):1: lua failed (previous DevelopGravity\LuaExt\Exception\RuntimeError: soft from destructor)
a destructor calls the sandbox:
  Caller destructs, its sandbox call gives [5]
  the nested call returned
slow destructors: returned, 5 had run when the nested call returned
the receiver of the running method is released by hand:
  run starts
  run ends and still reads its own value 5
  Receiver destructs
int(7)
the callable that is running is released by hand:
  go starts
  go ends and still reads its own value 7
  Worker destructs
int(2)
