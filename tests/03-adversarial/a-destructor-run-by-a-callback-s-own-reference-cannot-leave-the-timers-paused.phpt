--TEST--
A destructor the cycle collector runs when a callback gives back its own reference to its object runs as a host frame
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
zend.enable_gc=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A callback takes its own reference to the object it runs on and gives it back when it
// returns. Giving a reference back registers the object as a possible garbage cycle root,
// and with PHP's root buffer full that runs the cycle collector there, with the destructors
// of unrelated objects. One of them pauses the sandbox's timers, as a callback may. If that
// release is not a host frame, nothing undoes the pause and the rest of the script runs
// unbilled: its busy loop is never stopped by the CPU limit.

final class Worker
{
	/** A property, so that the engine can see the object as part of a cycle. */
	public ?Worker $partner = null;

	public function run(): int
	{
		return 1;
	}
}

final class Cycle
{
	public static ?Sandbox $sandbox = null;

	public ?Cycle $self = null;

	public function __construct(public readonly bool $pauses)
	{
		$this->self = $this;
	}

	public function __destruct()
	{
		if ($this->pauses) {
			(void) self::$sandbox?->pauseTimers();
		}
	}
}

/*
 * The root buffer is filled to within `margin` roots of the collector's threshold, one
 * cycle pausing, and the last callback of the script is the one whose release crosses it:
 * a later callback would reopen the clocks as it returns, whoever left them paused.
 */
$stopped = 0;
$rounds = 6;

for ($margin = 1; $margin <= $rounds; $margin++) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0),
	));
	Cycle::$sandbox = $sandbox;
	$sandbox->registerLibrary('lib', ['last' => [new Worker(), 'run']]);
	gc_collect_cycles();
	$sandbox->registerLibrary('host', [
		'arm' => static function () use ($margin): void {
			gc_collect_cycles();
			new Cycle(true);

			for ($index = gc_status()['threshold'] - gc_status()['roots'] - $margin; $index > 0; $index--) {
				new Cycle(false);
			}
		},
	]);

	try {
		(void) $sandbox->eval(<<<'LUA'
			host.arm()
			lib.last()
			local spin = 0
			for i = 1, 400000000 do spin = spin + i end
			LUA);
	} catch (CpuLimitError) {
		$stopped++;
	}

	Cycle::$sandbox = null;
	gc_collect_cycles();
	$sandbox->close();
}

echo $stopped === $rounds ? "the busy loop was stopped by the CPU limit in every round\n" : "the busy loop ran unbilled in " . ($rounds - $stopped) . " of $rounds rounds\n";
?>
--EXPECT--
the busy loop was stopped by the CPU limit in every round
