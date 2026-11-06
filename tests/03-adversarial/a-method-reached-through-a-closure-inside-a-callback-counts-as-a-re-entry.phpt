--TEST--
A method reached through a closure from inside a callback counts as a re-entry, exactly as a direct call does
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (!function_exists('luaext_debug_host_entry_depth')) {
	echo 'skip needs a build with --enable-luaext-debug';
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;

$sandbox = new Sandbox();
$readings = [];

$sandbox->registerLibrary('host', [
	'depth' => static function (string $where) use ($sandbox, &$readings): int {
		$readings[$where] = luaext_debug_host_entry_depth($sandbox);

		return 0;
	},
	'reenter' => static function () use ($sandbox): int {
		/** @var LuaFunction $function */
		$function = $sandbox->eval('return function(where) host.depth(where) end', '=make')[0];

		(void) ($sandbox->eval(...))('host.depth("first-class eval")', '=a');
		(void) (Closure::fromCallable([$sandbox, 'eval']))('host.depth("fromCallable eval")', '=b');
		(void) (new ReflectionMethod(Sandbox::class, 'eval'))->getClosure($sandbox)('host.depth("reflection eval")', '=c');
		(void) ($sandbox->call(...))('host.depth', 'first-class call');
		(void) ($function->call(...))('LuaFunction::call closure');
		(void) ($function(...))('LuaFunction::__invoke closure');
		(void) (new ReflectionMethod(LuaFunction::class, 'call'))->getClosure($function)('reflection LuaFunction::call');

		return 0;
	},
]);

(void) $sandbox->eval('host.reenter()', '=outer');

foreach ($readings as $where => $depth) {
	printf("%s: %d\n", $where, $depth);
}
?>
--EXPECT--
first-class eval: 1
fromCallable eval: 1
reflection eval: 1
first-class call: 1
LuaFunction::call closure: 1
LuaFunction::__invoke closure: 1
reflection LuaFunction::call: 1
