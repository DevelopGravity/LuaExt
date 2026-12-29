--TEST--
[$closure, '__invoke'] is held to the closure's own signature, and a closure that wraps a magic method still accepts every argument through it
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// PHP builds a trampoline for the array form, flagged like the one of a __call method, but it
// carries the closure's signature: arity, types and by-reference parameters all apply.

final class Magic
{
	public function __call(string $name, array $arguments): string
	{
		return $name . '(' . count($arguments) . ')';
	}
}

$typed = static function (int $number): int { return $number; };
$none = static function (): string { return 'none'; };
$byReference = static function (int &$number): int { return $number; };
$variadic = static function (int ...$numbers): int { return array_sum($numbers); };
$magic = Closure::fromCallable([new Magic(), 'anything']);

$sandbox = new Sandbox();
$sandbox->registerLibrary('host', [
	'typed' => [$typed, '__invoke'],
	'none' => [$none, '__invoke'],
	'by_reference' => [$byReference, '__invoke'],
	'variadic' => [$variadic, '__invoke'],
	'magic' => [$magic, '__invoke'],
	'typed_direct' => $typed,
	'none_direct' => $none,
]);

$calls = [
	'typed(1)' => 'host.typed(1)',
	'typed(1, 2, 3)' => 'host.typed(1, 2, 3)',
	'typed("5")' => 'host.typed("5")',
	'typed()' => 'host.typed()',
	'none()' => 'host.none()',
	'none(1)' => 'host.none(1)',
	'by_reference(1)' => 'host.by_reference(1)',
	'variadic(1, 2, 3)' => 'host.variadic(1, 2, 3)',
	'variadic(1, "2")' => 'host.variadic(1, "2")',
	'magic(1, 2, 3, 4, 5)' => 'host.magic(1, 2, 3, 4, 5)',
	'typed_direct(1, 2, 3)' => 'host.typed_direct(1, 2, 3)',
	'none_direct(1)' => 'host.none_direct(1)',
];

foreach ($calls as $label => $call) {
	[$line] = $sandbox->eval("local ok, result = pcall(function() return $call end) return tostring(ok) .. ': ' .. tostring(result)");
	echo str_pad($label, 24), $line, "\n";
}
?>
--EXPECT--
typed(1)                true: 1
typed(1, 2, 3)          false: typed expects at most 1 argument(s), 3 given
typed("5")              false: typed: argument #1 ($number) must be of type int, string given
typed()                 false: typed expects at least 1 argument(s), 0 given
none()                  true: none
none(1)                 false: none expects at most 0 argument(s), 1 given
by_reference(1)         false: by_reference: argument #1 ($number) is passed by reference, which cannot cross from Lua
variadic(1, 2, 3)       true: 6
variadic(1, "2")        false: variadic: argument #2 ($numbers) must be of type int, string given
magic(1, 2, 3, 4, 5)    true: anything(5)
typed_direct(1, 2, 3)   false: typed_direct expects at most 1 argument(s), 3 given
none_direct(1)          false: none_direct expects at most 0 argument(s), 1 given
