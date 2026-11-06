--TEST--
A Sandbox or LuaFunction method reached through a first-class callable, Closure::fromCallable() or ReflectionMethod::getClosure() runs its own handler
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;

$sandbox = new Sandbox();
$function = $sandbox->eval('return function(x) return x * 2 end', '=make')[0];

/* Sandbox::call and LuaFunction::call share a name, so each is exercised. */
$eval = $sandbox->eval(...);
var_dump($eval('return 1 + 1', '=fcc')[0]);

$call = $function->call(...);
var_dump($call(21)[0]);

$invoke = $function(...);
var_dump(array_map(static fn (int $value): mixed => $invoke($value)[0], [1, 2]));

$sandboxCall = $sandbox->call(...);
var_dump($sandboxCall('string.upper', 'abc')[0]);

var_dump(Closure::fromCallable([$sandbox, 'isClosed'])());
var_dump((new ReflectionMethod(Sandbox::class, 'isClosed'))->getClosure($sandbox)());
var_dump((new ReflectionMethod(LuaFunction::class, 'isValid'))->getClosure($function)());
var_dump((new ReflectionMethod(LuaFunction::class, 'call'))->getClosure($function)(4)[0]);

/* Static methods reach the gate through a closure with no object. */
var_dump(Closure::fromCallable([Sandbox::class, 'luaVersion'])() === Sandbox::luaVersion());
var_dump((new ReflectionMethod(Sandbox::class, 'extensionVersion'))->getClosure()() === Sandbox::extensionVersion());
$features = Sandbox::features(...);
var_dump(is_array($features()));
?>
--EXPECT--
int(2)
int(42)
array(2) {
  [0]=>
  int(2)
  [1]=>
  int(4)
}
string(3) "ABC"
bool(false)
bool(false)
bool(true)
int(8)
bool(true)
bool(true)
bool(true)
