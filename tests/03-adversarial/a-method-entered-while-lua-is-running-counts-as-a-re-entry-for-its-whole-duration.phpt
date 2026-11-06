--TEST--
Every Sandbox and LuaFunction method entered while a call into Lua is running is counted as a re-entry until it returns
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

use DevelopGravity\LuaExt\Sandbox;

/*
 * The count is what keeps the outer script's finalisers waiting while host code that no
 * bracket names (a destructor the engine runs on its own) re-enters the sandbox. A
 * destructor cannot be steered to a place with no bracket, so this reads the count
 * itself, from a callback the re-entered call makes: the callback is outside every
 * method, so only the method wrapper can have raised it.
 */
$sandbox = new Sandbox();
$readings = [];

$sandbox->registerLibrary('host', [
	'depth' => static function (string $where) use ($sandbox, &$readings): int {
		$readings[$where] = luaext_debug_host_entry_depth($sandbox);

		return 0;
	},
	'reenter' => static function () use ($sandbox, &$readings): int {
		$readings['callback'] = luaext_debug_host_entry_depth($sandbox);
		(void) $sandbox->eval('return host.depth("eval")', '=inner');
		(void) $sandbox->call('host.depth', 'call');
		(void) $sandbox->eval('host.depth("after")', '=inner');

		return 0;
	},
]);

(void) $sandbox->eval('host.depth("outermost") host.reenter()', '=outer');

foreach ($readings as $where => $depth) {
	printf("%s: %d\n", $where, $depth);
}
?>
--EXPECT--
outermost: 0
callback: 0
eval: 1
call: 1
after: 1
