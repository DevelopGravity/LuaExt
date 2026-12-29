--TEST--
A sandbox closed by a destructor that then suspends its Fiber still has every other queued destructor run when that Fiber is destroyed
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\ClosedSandboxError;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The first destructor of a drain closes the sandbox and suspends its Fiber, with the rest
// of the detached queue in that Fiber's frame. Resuming the Fiber releases the rest. When
// the Fiber is destroyed instead, nothing drains a closed sandbox again, so the destroyed
// frame must release what it holds itself, and the queue's storage with it.

final class Doorstop
{
	public static ?Sandbox $sandbox = null;
	public static bool $armed = false;
	public static int $destructed = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		self::$destructed++;

		if (self::$armed) {
			self::$armed = false;
			self::$sandbox?->close();
			Fiber::suspend('suspended in the first destructor');
		}
	}
}

const COUNT = 10;
const LIMIT = 2 * 1024 * 1024;

function build(bool $tight): Sandbox
{
	Doorstop::$armed = false;
	Doorstop::$destructed = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: $tight
			? new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, memoryBytes: LIMIT)
			: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0),
	));
	Doorstop::$sandbox = $sandbox;
	$sandbox->registerClass(Doorstop::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'failBig' => static fn() => throw new RuntimeError(str_repeat('m', 1_700_000)),
	]);

	return $sandbox;
}

/** Runs $work in a Fiber until the first destructor suspends it, then returns the Fiber. */
function suspendedInTheDrain(callable $work): Fiber
{
	$fiber = new Fiber($work);
	echo '  ', $fiber->start() ?? 'the Fiber finished without suspending', "\n";

	return $fiber;
}

echo "-- the outermost drain\n";
foreach (['the Fiber is destroyed' => false, 'the Fiber is resumed' => true] as $title => $resume) {
	$sandbox = build(false);
	Doorstop::$armed = true;
	$fiber = suspendedInTheDrain(static fn() => $sandbox->eval(
		'for i = 1, ' . COUNT . ' do local doorstop = Doorstop.new() end collectgarbage()'
	));
	echo '  after the suspension: ', Doorstop::$destructed, " of ", COUNT, ' destructed, closed: ', json_encode($sandbox->isClosed()), "\n";

	if ($resume) {
		$fiber->resume();
	}

	unset($fiber);
	gc_collect_cycles();
	echo "  $title: ", Doorstop::$destructed, " of ", COUNT, " destructed\n";
}

echo "-- the run at the start of the next call\n";
foreach (['the Fiber is destroyed' => false, 'the Fiber is resumed' => true] as $title => $resume) {
	$sandbox = build(true);

	try {
		(void) $sandbox->eval(<<<'LUA'
			host.times(1, function()
				pcall(host.failBig)
				for i = 1, 5 do local doorstop = Doorstop.new() end
				setmetatable({}, {__gc = function() end})
				collectgarbage()
				LIVE = {}
				for i = 1, 45 do LIVE[i] = string.rep('x', 9000) end
			end)
			LUA);
	} catch (MemoryLimitError) {
	}

	Doorstop::$destructed = 0;
	Doorstop::$armed = true;
	$fiber = suspendedInTheDrain(static function () use ($sandbox): void {
		try {
			(void) $sandbox->eval('return 1');
		} catch (ClosedSandboxError) {
			echo "  the call is refused: the sandbox was closed meanwhile\n";
		}
	});
	echo '  after the suspension: ', Doorstop::$destructed, ' destructed, closed: ', json_encode($sandbox->isClosed()), "\n";

	if ($resume) {
		$fiber->resume();
	}

	unset($fiber);
	gc_collect_cycles();
	echo "  $title: ", Doorstop::$destructed, " destructed\n";
}
?>
--EXPECT--
-- the outermost drain
  suspended in the first destructor
  after the suspension: 1 of 10 destructed, closed: true
  the Fiber is destroyed: 10 of 10 destructed
  suspended in the first destructor
  after the suspension: 1 of 10 destructed, closed: true
  the Fiber is resumed: 10 of 10 destructed
-- the run at the start of the next call
  suspended in the first destructor
  after the suspension: 1 destructed, closed: true
  the Fiber is destroyed: 5 destructed
  suspended in the first destructor
  after the suspension: 1 destructed, closed: true
  the call is refused: the sandbox was closed meanwhile
  the Fiber is resumed: 5 destructed
