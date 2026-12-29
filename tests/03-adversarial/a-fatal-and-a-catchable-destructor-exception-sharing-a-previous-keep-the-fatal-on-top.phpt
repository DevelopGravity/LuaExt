--TEST--
Two exceptions from queued destructors, with a shared previous exception or separate ones, are both chained or released once, the fatal one on top, in either order
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The outermost drain ranks what destructors throw: a fatal exception above a catchable one,
// the other beneath it. The engine refuses to chain an exception that shares a link with the
// one it is added to and releases it instead, which can run its destructor in the middle of
// the pass. An exception that cannot be chained is queued and released once, later.

final class Counted extends LogicException
{
	public static int $destructed = 0;

	public function __destruct() { self::$destructed++; }
}

final class CountedCatchable extends RuntimeError
{
	public static int $destructed = 0;

	public function __destruct() { self::$destructed++; }
}

final class Doorstop
{
	/** @var list<Closure(): Throwable> */
	public static array $plan = [];
	public static int $calls = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw (self::$plan[self::$calls++])();
	}
}

function chain(?Throwable $exception): string
{
	$names = [];

	for (; $exception !== null; $exception = $exception->getPrevious()) {
		$names[] = $exception::class . '(' . $exception->getMessage() . ')';
	}

	return implode(' <- ', $names);
}

foreach (['fatal first' => [true, false], 'catchable first' => [false, true]] as $title => $order) {
  foreach ([false, true] as $shared) {
	$label = $title . ($shared ? ', shared previous' : ', separate previous');
	$root = new LogicException('root');
	Counted::$destructed = 0;
	CountedCatchable::$destructed = 0;
	Doorstop::$calls = 0;
	// Made when the destructor runs, so that the pass holds the only reference to each.
	Doorstop::$plan = array_map(
		static fn(bool $fatal): Closure => static fn(): Throwable => $fatal
			? new Counted('fatal', 0, $shared ? $root : new LogicException('own root'))
			: new CountedCatchable('catchable', 0, $shared ? $root : new LogicException('other root')),
		$order,
	);

	$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
	$sandbox->registerClass(Doorstop::class);

	try {
		(void) $sandbox->eval('do local first = Doorstop.new() local second = Doorstop.new() end collectgarbage() return 1');
		echo "$label: returned\n";
	} catch (Throwable $thrown) {
		echo "$label: ", chain($thrown), "\n";
	}

	echo '  destructors run: ', Doorstop::$calls, '; destructed so far: fatal ', Counted::$destructed, ', catchable ', CountedCatchable::$destructed, "\n";
	$thrown = null;
	Doorstop::$plan = [];
	$sandbox->close();
	echo '  once released: fatal ', Counted::$destructed, ', catchable ', CountedCatchable::$destructed, "\n";
  }
}
?>
--EXPECT--
fatal first, separate previous: Counted(fatal) <- LogicException(own root) <- CountedCatchable(catchable) <- LogicException(other root)
  destructors run: 2; destructed so far: fatal 0, catchable 0
  once released: fatal 1, catchable 1
fatal first, shared previous: Counted(fatal) <- LogicException(root)
  destructors run: 2; destructed so far: fatal 0, catchable 0
  once released: fatal 1, catchable 1
catchable first, separate previous: Counted(fatal) <- LogicException(own root) <- CountedCatchable(catchable) <- LogicException(other root)
  destructors run: 2; destructed so far: fatal 0, catchable 0
  once released: fatal 1, catchable 1
catchable first, shared previous: Counted(fatal) <- LogicException(root)
  destructors run: 2; destructed so far: fatal 0, catchable 0
  once released: fatal 1, catchable 1
