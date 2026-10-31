--TEST--
The callable check is pure C: a Lua string never resolves, so the gate runs no host PHP
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

$sandbox = new Sandbox();
$sandbox->registerLibrary('t', [
	'run' => static fn (callable $fn): string => 'ran',
]);

$probe = static function (string $label, string $expression) use ($sandbox): void {
	$result = $sandbox->eval(
		"local ok, value = pcall(function() return {$expression} end) " .
		'if ok then return "ok", tostring(value) end return "err", tostring(value)',
		'=probe',
	);

	printf("%-16s %s: %s\n", $label, $result[0], $result[1]);
};

// A function value is callable; a name is never resolved, however PHP would
// read it. Hosts wanting a name must declare string.
$probe('fn', 't.run(function() end)');
$probe('name-string', 't.run("strtoupper")');
$probe('bad-string', 't.run("no_such_function_here")');

// Naming a class never reaches the autoloader.
$defined = 0;
spl_autoload_register(static function (string $class) use (&$defined): void {
	$defined++;
});
$probe('autoload-miss', 't.run("GateProbe\\\\Quiet::m")');
var_dump($defined);

// And the sandbox survived all of it.
var_dump($sandbox->eval('return t.run(function() end)')[0]);

$sandbox->close();

?>
--EXPECT--
fn               ok: ran
name-string      err: run: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
bad-string       err: run: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
autoload-miss    err: run: argument #1 ($fn) must be of type callable, string given (a Lua string or table never satisfies callable; pass a function)
int(0)
string(3) "ran"
