--TEST--
A refused conversion names the start of its path, as far as the message holds, at the deepest nesting
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConversionError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// This pins the text of the message; it also passes with a recursive renderer, whose depth
// ended inside PHP's own reserve below its limit, which a phpt cannot see.
// The path is cut at 319 bytes, outermost level first. The longest keyed chain that
// reaches it is the deepest the limit allows, 512 levels; the shortest key, an integer
// of one digit, shows 106 of them.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(maxConversionDepth: 512)));

foreach (['child' => '["child"]', 0 => '[0]'] as $key => $step) {
	$value = ['leaf' => 1];

	for ($level = 0; $level < 520; $level++) {
		$value = [$key => $value];
	}

	try {
		$sandbox->setGlobal('deep', $value);
		echo "NOT REFUSED\n";
	} catch (ConversionError $error) {
		$expected = 'Cannot convert a PHP array nested deeper than 512 levels to Lua at '
			. substr('value' . str_repeat($step, 600), 0, 319);
		echo $error->getMessage() === $expected ? "php->lua path as expected\n" : "WRONG: {$error->getMessage()}\n";
	}
}

try {
	(void) $sandbox->eval('local top = {} local node = top for _ = 1, 520 do node.child = {} node = node.child end return top');
	echo "NOT REFUSED\n";
} catch (ConversionError $error) {
	$expected = 'Cannot convert a Lua table nested deeper than 512 levels to PHP at '
		. substr('return value 1' . str_repeat('["child"]', 600), 0, 319);
	echo $error->getMessage() === $expected ? "lua->php path as expected\n" : "WRONG: {$error->getMessage()}\n";
}

// A short path is written whole.
try {
	$sandbox->setGlobal('shallow', ['a' => ['b' => fopen('php://memory', 'r')]]);
} catch (ConversionError $error) {
	echo str_ends_with($error->getMessage(), 'at value["a"]["b"]') ? "short path whole\n" : "WRONG: {$error->getMessage()}\n";
}
?>
--EXPECT--
php->lua path as expected
php->lua path as expected
lua->php path as expected
short path whole
