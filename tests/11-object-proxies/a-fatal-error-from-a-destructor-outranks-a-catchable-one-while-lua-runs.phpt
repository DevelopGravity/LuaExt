--TEST--
While Lua still runs, a fatal exception outranks a catchable one whoever threw it, and the other stays reachable through getPrevious()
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

// The class on top of a pending exception decides whether the script's pcall may catch
// it. At the outermost return the call's own exception stays on top, because the host
// receives the chain there. Anywhere the chain goes on into the script (a nested call
// returning to a callback, the references a callback gives back as it returns) a fatal
// exception must be on top, whichever of the two was thrown last: a script must not be
// able to turn a fatal into a caught error by failing a call of its own.

final class Hard
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new LogicException('hard');
	}
}

final class Soft
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new RuntimeError('soft');
	}
}

/** A method that fails with something fatal, on an object whose destructor throws something catchable. */
final class Receiver
{
	public static string $failure = 'hard';

	#[LuaMethod]
	public function run(mixed $callback): void
	{
		(void) $callback();

		throw self::$failure === 'hard' ? new LogicException('hard from the method') : new RuntimeError('soft from the method');
	}

	public function __destruct()
	{
		throw new RuntimeError('soft from the destructor');
	}
}

/** The same for a callable bound to an object. */
final class Worker
{
	public ?LuaFunction $finalise = null;

	public function go(): void
	{
		(void) $this->finalise?->call();

		throw new LogicException('hard from go');
	}

	public function __destruct()
	{
		throw new RuntimeError('soft from the destructor');
	}
}

/** @var list<string> $marks */
$marks = [];

$build = static function (bool $trusted) use (&$marks): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true, debugMutate: $trusted, debugIntrospect: $trusted),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0),
	));
	$sandbox->registerClass(Hard::class);
	$sandbox->registerClass(Soft::class);
	$sandbox->registerClass(Receiver::class);
	$sandbox->registerLibrary('host', [
		'makeReceiver' => static fn(): Receiver => new Receiver(),
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'mark' => static function (string $text) use (&$marks): void {
			$marks[] = $text;
		},
	]);

	return $sandbox;
};

/** What the host receives, with the chain it carries. */
$run = static function (Sandbox $sandbox, string $script) use (&$marks): void {
	$marks = [];

	try {
		(void) $sandbox->eval($script);
		echo '  the call finished, the script went on: ', json_encode($marks), "\n";
	} catch (Throwable $thrown) {
		$chain = [];

		for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
			$chain[] = $link::class . ': ' . $link->getMessage();
		}

		echo '  the host got ', implode(' <- ', $chain), '; the script went on: ', json_encode($marks), "\n";
	}
};

$sandbox = $build(false);

echo "-- a nested call fails after a fatal destructor ran: the host gets the fatal one\n";
$run($sandbox, <<<'LUA'
	local ok, err = pcall(host.times, 1, function()
		do local object = Hard.new() end
		collectgarbage() collectgarbage()
		error('mine')
	end)
	host.mark('went on')
	LUA);

echo "-- the same without the failure of its own\n";
$run($sandbox, <<<'LUA'
	local ok, err = pcall(host.times, 1, function()
		do local object = Hard.new() end
		collectgarbage() collectgarbage()
	end)
	host.mark('went on')
	LUA);

echo "-- a catchable destructor under a failed nested call changes nothing: the script catches it\n";
$run($sandbox, <<<'LUA'
	local ok, err = pcall(host.times, 1, function()
		do local object = Soft.new() end
		collectgarbage() collectgarbage()
		error('mine')
	end)
	host.mark('went on, ' .. tostring(ok) .. ', ' .. tostring(err))
	LUA);
$sandbox->close();

$sandbox = $build(true);

echo "-- a receiver released by hand: its method fails with a fatal and its destructor throws a catchable one\n";
Receiver::$failure = 'hard';
$run($sandbox, <<<'LUA'
	local receiver = host.makeReceiver()
	local metatable = debug.getmetatable(receiver)
	local ok, err = pcall(receiver.run, receiver, function() metatable.__gc(receiver) end)
	host.mark('went on')
	LUA);

echo "-- and with a catchable failure of the method the destructor's is newer, as for the engine\n";
Receiver::$failure = 'soft';
$run($sandbox, <<<'LUA'
	local receiver = host.makeReceiver()
	local metatable = debug.getmetatable(receiver)
	local ok, err = pcall(receiver.run, receiver, function() metatable.__gc(receiver) end)
	host.mark('went on, ' .. tostring(ok) .. ', ' .. tostring(err))
	LUA);

echo "-- a callable released by hand with the object it is bound to\n";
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
$run($sandbox, "local ok, err = pcall(kept) host.mark('went on')");
$sandbox->close();
?>
--EXPECT--
-- a nested call fails after a fatal destructor ran: the host gets the fatal one
  the host got LogicException: hard <- DevelopGravity\LuaExt\Exception\RuntimeError: (eval):4: mine; the script went on: []
-- the same without the failure of its own
  the host got LogicException: hard; the script went on: []
-- a catchable destructor under a failed nested call changes nothing: the script catches it
  the call finished, the script went on: ["went on, false, (eval):4: mine"]
-- a receiver released by hand: its method fails with a fatal and its destructor throws a catchable one
  the host got LogicException: hard from the method <- DevelopGravity\LuaExt\Exception\RuntimeError: soft from the destructor; the script went on: []
-- and with a catchable failure of the method the destructor's is newer, as for the engine
  the call finished, the script went on: ["went on, false, soft from the destructor"]
-- a callable released by hand with the object it is bound to
  the host got LogicException: hard from go <- DevelopGravity\LuaExt\Exception\RuntimeError: soft from the destructor; the script went on: []
