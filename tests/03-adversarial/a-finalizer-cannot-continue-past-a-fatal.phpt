--TEST--
A __gc finaliser that raises a fatal stops the script, instead of becoming a warning
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// GCTM turns any finaliser error into a warning and the script runs on, so a
// finaliser could probe policy by whether the code after the sweep ran. The
// final class was already right (the latch is delivered at the end of the call);
// what matters here is that host.mark() after the sweep never runs.

$stored = new LogicException('the host broke');

$cases = [
	'feature' => 'string.dump(function() end)',
	'host' => 'host.fail()',
	'ordinary' => 'error("just a bug")',
];

foreach ($cases as $label => $body) {
	$marks = 0;
	$sandbox = new Sandbox(new SandboxConfig());
	$sandbox->registerLibrary('host', [
		'mark' => static function () use (&$marks): void { $marks++; },
		'fail' => static function () use ($stored): never { throw $stored; },
	]);

	$code = 'setmetatable({}, {__gc = function() ' . $body . ' end}) collectgarbage() collectgarbage() host.mark() return "continued"';

	try {
		$result = $sandbox->eval($code, '=finaliser');
		printf("%-8s => RETURNED %s, marks=%d\n", $label, json_encode($result[0]), $marks);
	} catch (Throwable $error) {
		$class = (new ReflectionClass($error))->getShortName();
		$detail = $error === $stored ? ' (the host\'s own object)' : '';
		printf("%-8s => %s%s, marks=%d\n", $label, $class, $detail, $marks);
	}

	$sandbox->close();
}

?>
--EXPECT--
feature  => FeatureNotGrantedError, marks=0
host     => LogicException (the host's own object), marks=0
ordinary => RETURNED "continued", marks=1
