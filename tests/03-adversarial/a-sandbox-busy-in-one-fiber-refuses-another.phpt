--TEST--
A sandbox with a call suspended in one Fiber refuses calls from another Fiber
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

function attempt(string $label, callable $action): void
{
	try {
		$action();
		echo $label, ": allowed\n";
	} catch (ConfigurationError $refused) {
		echo $label, ': ', $refused->getMessage(), "\n";
	}
}

/** A registered host class whose destructor calls back into its sandbox. */
final class Probe
{
	public static ?Sandbox $sandbox = null;

	#[LuaMethod]
	public function __construct()
	{
	}

	public function __destruct()
	{
		echo 'destructor: ', json_encode(self::$sandbox->eval('return 2')), "\n";
	}
}

function bounded(): SandboxConfig
{
	return new SandboxConfig(limits: new Limits(cpuSeconds: 10.0, wallClockSeconds: 20.0));
}

// Two Fibers working one sandbox, the second entering over the first's open frames.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('host', ['await' => static fn(string $tag): mixed => Fiber::suspend($tag)]);
$lua = 'local tag, depth = ... local function deep(n) if n == 0 then return host.await(tag) end '
	. 'local r = deep(n - 1) return r end return deep(depth)';
$task = static fn(string $tag, int $depth): Fiber => new Fiber(
	static function () use ($sandbox, $lua, $tag, $depth): void {
		$result = $sandbox->compile($lua)->call($tag, $depth);
		echo "$tag finished: ", json_encode($result), "\n";
	}
);
$first = $task('A', 3);
$second = $task('B', 40);
$first->start();
attempt('second Fiber', static fn() => $second->start());
$first->resume('first');
(void) $sandbox->eval('local x = {} for i = 1, 10000 do x[i] = {i} end collectgarbage()');
echo "end\n";
echo 'after the first Fiber ended: ', json_encode($sandbox->eval('return 1')), "\n";

// A suspended Fiber destroyed from inside a nested call on the same sandbox.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['await' => static fn(): mixed => Fiber::suspend(1)]);
$suspended = new Fiber(static function () use ($sandbox): void {
	try {
		(void) $sandbox->eval('return h.await()');
	} finally {
		echo "fiber finally\n";
	}
});
$sandbox->registerLibrary('k', ['kill' => static function () use (&$suspended): string {
	$suspended = null;

	return 'killed';
}]);
$suspended->start();
attempt('kill from a nested call', static fn() => $sandbox->eval('return k.kill()'));
echo "end of script\n";
$suspended->resume('resumed');
echo 'after the suspended Fiber ended: ', json_encode($sandbox->eval('return 1')), "\n";

// Every other entry, from the wrong Fiber.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['await' => static fn(): mixed => Fiber::suspend(1)]);
[$function] = $sandbox->eval('return function() return 7 end');
$holder = new Fiber(static function () use ($sandbox): void {
	$result = $sandbox->eval('return h.await()');
	echo 'holder finished: ', json_encode($result), "\n";
});
$holder->start();
attempt('LuaFunction::call', static fn() => $function->call());
attempt('LuaFunction::__invoke', static fn() => $function());
attempt('Sandbox::setGlobal', static fn() => $sandbox->setGlobal('late', 1));
attempt('Sandbox::getGlobal', static fn() => $sandbox->getGlobal('late'));
attempt('Sandbox::registerLibrary', static fn() => $sandbox->registerLibrary('late', ['f' => static fn(): int => 1]));
attempt('Sandbox::compile', static fn() => $sandbox->compile('return 1'));
attempt('Sandbox::call', static fn() => $sandbox->call('print'));
attempt('Sandbox::wrapCallable', static fn() => $sandbox->wrapCallable(static fn(): int => 1));
attempt('Sandbox::setLimits', static fn() => $sandbox->setLimits(new Limits(cpuSeconds: 5.0)));
attempt('Sandbox::getOutput', static fn() => $sandbox->getOutput());
attempt('Sandbox::close', static fn() => $sandbox->close());
$holder->resume('resumed');
echo 'after the holder ended: ', json_encode($sandbox->eval('return 1')), "\n";
echo 'the handle still works: ', json_encode($function->call()), "\n";

// Work the host does without a method call keeps running while the sandbox is busy:
// handles freed and the cycle collector run from another Fiber.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['await' => static fn(): mixed => Fiber::suspend(1)]);
$handles = [];
for ($index = 0; $index < 100; $index++) {
	[$handles[]] = $sandbox->eval("return function() return $index end");
}
$holder = new Fiber(static function () use ($sandbox): void {
	$result = $sandbox->eval(
		'local function deep(n) if n == 0 then return h.await() end local r = deep(n - 1) return r end return deep(120)'
	);
	echo 'holder finished: ', json_encode($result), "\n";
});
$holder->start();
$bystander = new Fiber(static function () use (&$handles): void {
	$handles = [];
	gc_collect_cycles();
	echo "handles freed and collector run\n";
});
$bystander->start();
$holder->resume('back');
echo json_encode($sandbox->eval('collectgarbage() return 1')), "\n";

// A PHP object the script released is destroyed when the call that held it returns, not before.
$sandbox = new Sandbox(bounded());
Probe::$sandbox = $sandbox;
$sandbox->registerClass(Probe::class);
$sandbox->registerLibrary('h', ['await' => static fn(): mixed => Fiber::suspend(1)]);
$holder = new Fiber(static function () use ($sandbox): void {
	$result = $sandbox->eval('local probe = Probe.new() probe = nil h.await() collectgarbage() return 5');
	echo 'holder finished: ', json_encode($result), "\n";
});
$holder->start();
attempt('collect while busy', static fn() => (new Fiber(static fn() => $sandbox->eval('collectgarbage()')))->start());
gc_collect_cycles();
echo "collector ran\n";
$holder->resume();

// A Fiber left suspended when the script ends is unwound without a fault.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['await' => static fn(): mixed => Fiber::suspend(1)]);
$abandoned = new Fiber(static function () use ($sandbox): void {
	(void) $sandbox->eval('return h.await()');
	echo "never\n";
});
$abandoned->start();
echo "end of script\n";
?>
--EXPECT--
second Fiber: This sandbox is busy: a call into it is still open in another Fiber
A finished: ["first"]
end
after the first Fiber ended: [1]
kill from a nested call: This sandbox is busy: a call into it is still open in another Fiber
end of script
fiber finally
after the suspended Fiber ended: [1]
LuaFunction::call: This sandbox is busy: a call into it is still open in another Fiber
LuaFunction::__invoke: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::setGlobal: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::getGlobal: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::registerLibrary: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::compile: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::call: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::wrapCallable: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::setLimits: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::getOutput: This sandbox is busy: a call into it is still open in another Fiber
Sandbox::close: Cannot close a sandbox while it is running: close() was called from inside a call into Lua, whose state is still executing
holder finished: ["resumed"]
after the holder ended: [1]
the handle still works: [7]
handles freed and collector run
holder finished: ["back"]
[1]
collect while busy: This sandbox is busy: a call into it is still open in another Fiber
collector ran
destructor: [2]
holder finished: [5]
end of script
