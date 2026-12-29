--TEST--
A script that calls a failing host function in a loop and catches each failure does not reach the memory limit for what it no longer holds
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host callback's return gives the garbage the script dropped a window to be released
// in, so a loop over host calls frees it as it goes. A callback that throws is the same
// loop (a retry, a validation): the window opens for it too, with its exception held aside
// while the finalisers and destructors run, and ranked against what they throw.

abstract class Counted
{
	/** @var array<string, int> */
	public static array $destructed = [];

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		self::$destructed[static::class] = (self::$destructed[static::class] ?? 0) + 1;
		$this->behave();
	}

	abstract protected function behave(): void;
}

final class Hard extends Counted
{
	protected function behave(): void
	{
		throw new LogicException('hard');
	}
}

final class Soft extends Counted
{
	protected function behave(): void
	{
		throw new RuntimeError('soft');
	}
}

final class Quiet extends Counted
{
	protected function behave(): void {}
}

/** @var list<string> $marks */
$marks = [];

$build = static function (int $memoryBytes = 2 * 1024 * 1024) use (&$marks): Sandbox {
	Counted::$destructed = [];
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, memoryBytes: $memoryBytes),
	));
	$sandbox->registerClass(Hard::class);
	$sandbox->registerClass(Soft::class);
	$sandbox->registerClass(Quiet::class);
	$sandbox->registerLibrary('host', [
		'fail' => static fn() => throw new RuntimeError('callback failed'),
		'failHard' => static fn() => throw new LogicException('callback failed hard'),
		'quietDestructed' => static fn(): int => Counted::$destructed[Quiet::class] ?? 0,
		'mark' => static function (string $text) use (&$marks): void {
			$marks[] = $text;
		},
	]);

	return $sandbox;
};

$report = static function (Sandbox $sandbox, string $script) use (&$marks): void {
	$marks = [];

	try {
		(void) $sandbox->eval($script);
		echo '  finished, the script went on: ', json_encode($marks), '; destructed ', json_encode(Counted::$destructed), "\n";
	} catch (Throwable $thrown) {
		$chain = [];

		for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
			$chain[] = $link::class . ': ' . $link->getMessage();
		}

		echo '  the host got ', implode(' <- ', $chain), '; the script went on: ', json_encode($marks),
			'; destructed ', json_encode(Counted::$destructed), "\n";
	}
};

echo "-- a loop whose callbacks all fail, then an allocation the budget has room for\n";
$sandbox = $build();

try {
	$result = $sandbox->eval(<<<'LUA'
		for i = 1, 20000 do pcall(host.fail) end
		local x = string.rep('x', 400 * 1024)
		return #x
		LUA);
	echo '  ', json_encode($result), "\n";
} catch (MemoryLimitError) {
	echo "  MemoryLimitError\n";
}

$sandbox->close();

echo "-- the same with two collections before the allocation\n";
$sandbox = $build();

try {
	$result = $sandbox->eval(<<<'LUA'
		for i = 1, 20000 do pcall(host.fail) end
		collectgarbage() collectgarbage()
		local x = string.rep('x', 400 * 1024)
		return #x
		LUA);
	echo '  ', json_encode($result), "\n";
} catch (MemoryLimitError) {
	echo "  MemoryLimitError\n";
}

$sandbox->close();

$sandbox = $build(64 * 1024 * 1024);

echo "-- a dropped object whose destructor is fatal, released as a callback fails: the script cannot catch it\n";
$report($sandbox, <<<'LUA'
	do local object = Hard.new() end
	collectgarbage() collectgarbage()
	local ok, err = pcall(host.fail)
	host.mark('went on')
	LUA);

echo "-- a destructor that is catchable under a failing callback: the callback's own is what the script catches\n";
$report($sandbox, <<<'LUA'
	do local object = Soft.new() end
	collectgarbage() collectgarbage()
	local ok, err = pcall(host.fail)
	host.mark('went on, ' .. tostring(ok) .. ', ' .. tostring(err))
	LUA);

echo "-- a quiet destructor is released as the callback fails, before the script goes on\n";
$report($sandbox, <<<'LUA'
	do local object = Quiet.new() end
	collectgarbage() collectgarbage()
	local ok, err = pcall(host.fail)
	host.mark('went on, ' .. tostring(ok) .. ', quiet destructed ' .. host.quietDestructed())
	LUA);

echo "-- a callback that fails fatally ends the call as before, with the destructor's exception chained under it\n";
$report($sandbox, <<<'LUA'
	do local object = Soft.new() end
	collectgarbage() collectgarbage()
	local ok, err = pcall(host.failHard)
	host.mark('went on')
	LUA);

echo "-- and the sandbox works afterwards\n";
$report($sandbox, "host.mark(tostring(1 + 1))");
$sandbox->close();
?>
--EXPECT--
-- a loop whose callbacks all fail, then an allocation the budget has room for
  [409600]
-- the same with two collections before the allocation
  [409600]
-- a dropped object whose destructor is fatal, released as a callback fails: the script cannot catch it
  the host got LogicException: hard <- DevelopGravity\LuaExt\Exception\RuntimeError: callback failed; the script went on: []; destructed {"Hard":1}
-- a destructor that is catchable under a failing callback: the callback's own is what the script catches
  finished, the script went on: ["went on, false, callback failed"]; destructed {"Hard":1,"Soft":1}
-- a quiet destructor is released as the callback fails, before the script goes on
  finished, the script went on: ["went on, false, quiet destructed 1"]; destructed {"Hard":1,"Soft":1,"Quiet":1}
-- a callback that fails fatally ends the call as before, with the destructor's exception chained under it
  the host got LogicException: callback failed hard <- DevelopGravity\LuaExt\Exception\RuntimeError: soft; the script went on: []; destructed {"Hard":1,"Soft":2,"Quiet":1}
-- and the sandbox works afterwards
  finished, the script went on: ["2"]; destructed {"Hard":1,"Soft":2,"Quiet":1}
