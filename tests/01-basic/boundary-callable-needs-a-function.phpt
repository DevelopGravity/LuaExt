--TEST--
A Lua string or table never satisfies a callable parameter; only a function or Closure does
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;

final class Box
{
	#[LuaMethod]
	public function __construct() {}

	#[LuaMethod]
	public function apply(callable $fn): string { return 'applied'; }

	#[LuaMethod]
	public static function make(callable ...$fns): int { return count($fns); }
}

final class Invokable
{
	public function __invoke(): string { return 'invoked'; }

	#[LuaMethod]
	public function ping(): string { return 'pong'; }
}

$sandbox = new Sandbox();
$sandbox->registerClass(Box::class);
$sandbox->registerClass(Invokable::class);
$sandbox->registerLibrary('t', [
	'only' => static fn (callable $fn): string => 'ran',
	'either' => static fn (callable|string $value): string => get_debug_type($value),
	'data' => static fn (callable|array $value): string => get_debug_type($value),
	'many' => static fn (callable ...$fns): int => count($fns),
	'closure' => static fn (): Closure => static fn (): int => 1,
]);
// Internal functions registered directly cross the same gate.
$sandbox->registerLibrary('arr', ['map' => 'array_map']);
$sandbox->setGlobal('inv', new Invokable());

$probe = static function (string $label, string $expression) use ($sandbox): void {
	$result = $sandbox->eval(
		"local ok, value = pcall(function() return {$expression} end) " .
		'if ok then return "ok", tostring(value) end return "err", tostring(value)',
		'=probe',
	);

	printf("%-22s %s: %s\n", $label, $result[0], $result[1]);
};

$probe('function', 't.only(function() end)');
$probe('name-string', 't.only("strtoupper")');
$probe('static-string', 't.only("Closure::fromCallable")');
$probe('table-callable', 't.only({"Box", "make"})');
$probe('union-string', 't.either("strtoupper")');
$probe('union-table', 't.either({"strtoupper"})');
$probe('union-array-table', 't.data({"x"})');
$probe('union-array-function', 't.data(function() end)');
$probe('variadic-ok', 't.many(function() end, function() end)');
$probe('variadic-string', 't.many(function() end, "strtoupper")');
$probe('internal-map', 'arr.map("php_uname", {"s"})');
$probe('internal-map-fn', '#arr.map(function(x) return x end, {"s"})');
$probe('proxy-method', 'Box.new():apply("shell_exec")');
$probe('proxy-method-fn', 'Box.new():apply(function() end)');
$probe('proxy-static', 'Box.make(function() end, {"a", "b"})');
$probe('invokable-object', 't.only(inv)');

$sandbox->close();

?>
--EXPECT--
function               ok: ran
name-string            err: only: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
static-string          err: only: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
table-callable         err: only: argument #1 ($fn) must be of type callable, array given (a Lua string or table never satisfies callable; pass a function)
union-string           ok: string
union-table            err: either: argument #1 ($value) must be of type callable|string, array given (a Lua string or table never satisfies callable; pass a function)
union-array-table      ok: array
union-array-function   ok: DevelopGravity\LuaExt\LuaFunction
variadic-ok            ok: 2
variadic-string        err: many: argument #2 ($fns) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
internal-map           err: map: argument #1 ($callback) must be of type ?callable, string given (a Lua string or table never satisfies callable; pass a function)
internal-map-fn        ok: 1
proxy-method           err: apply: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
proxy-method-fn        ok: applied
proxy-static           err: make: argument #2 ($fns) must be of type callable, array given (a Lua string or table never satisfies callable; pass a function)
invokable-object       err: only: argument #1 ($fn) must be of type callable, Invokable given
