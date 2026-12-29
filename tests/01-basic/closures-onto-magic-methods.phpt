--TEST--
A closure made from a __call or __callStatic method forwards every argument, while a function with a signature still refuses a surplus one
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Sandbox;

// A magic method has no signature. The closure PHP builds for one is an internal
// function with no argument information: Closure::fromCallable() leaves it neither
// variadic nor typed, so the declared count is zero and every argument is surplus to
// it, although the method it forwards to takes any number.

final class MagicInstance
{
	public function __call(string $name, array $arguments): string
	{
		return sprintf('instance %s(%d)', $name, count($arguments));
	}
}

final class Magic
{
	public static function __callStatic(string $name, array $arguments): string
	{
		return sprintf('static %s(%d)', $name, count($arguments));
	}
}

$object = new MagicInstance();

$callables = [
	'array_callable' => [$object, 'name'],
	'first_class_callable' => $object->name(...),
	'from_callable_instance' => Closure::fromCallable([$object, 'name']),
	'from_callable_static' => Closure::fromCallable('Magic::name'),
	'static_array_callable' => ['Magic', 'name'],
	'static_first_class_callable' => Magic::name(...),
];

$sandbox = new Sandbox();
$sandbox->registerLibrary('host', $callables + [
	'plain' => static function (): string { return 'plain'; },
	'strlen' => Closure::fromCallable('strlen'),
]);

foreach (array_keys($callables) as $label) {
	$sandbox->setGlobal('label', $label);
	[$line] = $sandbox->eval(<<<'LUA'
		local out = {}
		for _, count in ipairs({0, 2, 20}) do
			local arguments = {}
			for index = 1, count do arguments[index] = index end
			out[#out + 1] = host[label](table.unpack(arguments))
		end
		return table.concat(out, ", ")
	LUA);
	printf("%s: %s\n", $label, $line);
}

foreach (['plain' => 'host.plain(1)', 'strlen' => 'host.strlen("a", "b")'] as $label => $call) {
	try {
		(void) $sandbox->eval($call);
		echo "$label: accepted\n";
	} catch (RuntimeError $error) {
		printf("%s: %s\n", $label, $error->getMessage());
	}
}

$sandbox->close();

?>
--EXPECT--
array_callable: instance name(0), instance name(2), instance name(20)
first_class_callable: instance name(0), instance name(2), instance name(20)
from_callable_instance: instance name(0), instance name(2), instance name(20)
from_callable_static: static name(0), static name(2), static name(20)
static_array_callable: static name(0), static name(2), static name(20)
static_first_class_callable: static name(0), static name(2), static name(20)
plain: plain expects at most 0 argument(s), 1 given
strlen: strlen expects at most 1 argument(s), 2 given
