--TEST--
A callback may suspend its own Fiber, and the sandbox stays answerable while it waits
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

function bounded(): SandboxConfig
{
	return new SandboxConfig(limits: new Limits(cpuSeconds: 10.0, wallClockSeconds: 20.0));
}

function awaiting(): Sandbox
{
	$sandbox = new Sandbox(bounded());
	$sandbox->registerLibrary('h', ['await' => static fn(string $tag): mixed => Fiber::suspend($tag)]);

	return $sandbox;
}

// A callback that suspends and is resumed three times returns its value.
$sandbox = awaiting();
$fiber = new Fiber(static function () use ($sandbox): array {
	return $sandbox->eval('local a = h.await("one") local b = h.await("two") local c = h.await("three") return a .. b .. c');
});
echo json_encode([$fiber->start(), $fiber->resume('x'), $fiber->resume('y')]), "\n";
$fiber->resume('z');
echo json_encode($fiber->getReturn()), "\n";

// Two sandboxes interleave across two Fibers.
$left = awaiting();
$right = awaiting();
$leftFiber = new Fiber(static fn(): array => $left->eval('return h.await("L") .. h.await("L")'));
$rightFiber = new Fiber(static fn(): array => $right->eval('return h.await("R") .. h.await("R")'));
$leftFiber->start();
$rightFiber->start();
$leftFiber->resume('1');
$rightFiber->resume('2');
$leftFiber->resume('3');
$rightFiber->resume('4');
echo json_encode([$leftFiber->getReturn(), $rightFiber->getReturn()]), "\n";

// A nested eval() from a callback in the same Fiber works, in the main program and in a Fiber.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['nested' => static fn(): mixed => $sandbox->eval('return 40 + 2')[0]]);
echo json_encode($sandbox->eval('return h.nested()')), "\n";
$fiber = new Fiber(static fn(): array => $sandbox->eval('return h.nested()'));
$fiber->start();
echo json_encode($fiber->getReturn()), "\n";

// A nested call from a Fiber started inside the callback is refused, since that
// Fiber could suspend half-way: the sandbox cannot tell.
$sandbox = new Sandbox(bounded());
$sandbox->registerLibrary('h', ['inner' => static function () use ($sandbox): string {
	$inner = new Fiber(static fn(): array => $sandbox->eval('return 1'));
	try {
		$inner->start();
	} catch (Throwable $refused) {
		return get_class($refused);
	}

	return 'allowed';
}]);
echo json_encode($sandbox->eval('return h.inner()')), "\n";

// Destroying a suspended Fiber leaves the sandbox usable.
$sandbox = awaiting();
$fiber = new Fiber(static function () use ($sandbox): void {
	try {
		(void) $sandbox->eval('return h.await("held")');
	} finally {
		echo "unwound\n";
	}
});
$fiber->start();
unset($fiber);
gc_collect_cycles();
echo json_encode($sandbox->eval('return 1')), "\n";

// interrupt(), isClosed(), stats() and limits() answer from any Fiber while a call waits.
$sandbox = awaiting();
$holder = new Fiber(static function () use ($sandbox): void {
	try {
		(void) $sandbox->eval('return h.await("held")');
		echo "holder finished\n";
	} catch (Throwable $thrown) {
		echo 'holder: ', get_class($thrown), "\n";
	}
});
$holder->start();
$other = new Fiber(static function () use ($sandbox): void {
	echo 'isClosed: ', json_encode($sandbox->isClosed()), "\n";
	echo 'stats: ', $sandbox->stats()->liveCoroutines, "\n";
	echo 'limits: ', $sandbox->limits()->cpuSeconds, "\n";
	$sandbox->interrupt();
	echo "interrupt: ok\n";
});
$other->start();
echo 'isClosed from main: ', json_encode($sandbox->isClosed()), "\n";
echo 'stats from main: ', $sandbox->stats()->liveCoroutines, "\n";
$holder->resume('go');
echo json_encode($sandbox->eval('return 1')), "\n";
?>
--EXPECT--
["one","two","three"]
["xyz"]
[["13"],["24"]]
[42]
[42]
["DevelopGravity\\LuaExt\\Exception\\ConfigurationError"]
unwound
[1]
isClosed: false
stats: 0
limits: 10
interrupt: ok
isClosed from main: false
stats from main: 0
holder: DevelopGravity\LuaExt\Exception\HostAbortError
[1]
