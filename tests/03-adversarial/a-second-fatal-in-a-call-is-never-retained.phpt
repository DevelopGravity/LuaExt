--TEST--
A second fatal host exception in a call where one is already latched is released at once, and the first stays the host's own object
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// The latch keeps the first breach and delivers it. A later fatal can never be
// delivered, so keeping it on the error value only lets a script pin it: the
// inner <close> handler below raises a second fatal, and the outer one stashes
// the value that replaced the first in flight.
final class Second extends LogicException
{
	public function __destruct()
	{
		echo "second destructed\n";
	}
}

$first = new InvalidArgumentException('first');
$secondReference = null;

$sandbox = new Sandbox();
$sandbox->registerLibrary('host', [
	'first' => static function () use ($first): never { throw $first; },
	'second' => static function () use (&$secondReference): never {
		$exception = new Second('second');
		$secondReference = WeakReference::create($exception);

		throw $exception;
	},
]);

$code = <<<'LUA'
	stash = nil
	local outer <close> = setmetatable({}, {__close = function(_, e) stash = e end})
	local inner <close> = setmetatable({}, {__close = function() host.second() end})
	host.first()
LUA;

try {
	(void) $sandbox->eval($code, '=attack');
} catch (Throwable $error) {
	printf("delivered: %s, the host's own object: %s\n", $error::class, var_export($error === $first, true));
}

gc_collect_cycles();
printf("the second is released with the call: %s\n", var_export($secondReference->get() === null, true));
printf("the script kept a value: %s\n", var_export($sandbox->eval('return stash ~= nil')[0], true));

$sandbox->close();

?>
--EXPECT--
second destructed
delivered: InvalidArgumentException, the host's own object: true
the second is released with the call: true
the script kept a value: true
