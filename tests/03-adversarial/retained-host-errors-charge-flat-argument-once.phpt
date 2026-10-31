--TEST--
A large flat string argument is charged once, so the host still gets its own exception class
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
zend.exception_ignore_args=0
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class OrderRejected extends RuntimeError
{
}

// 3 MiB of Lua heap plus 3 MiB really pinned by the trace fits under 8 MiB.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'reject' => static function (string $payload): never {
		throw new OrderRejected('rejected');
	},
]);

try {
	(void) $sandbox->eval(
		'local s = string.rep("x", 3 * 1024 * 1024) local ok, e = pcall(host.reject, s) error(e, 0)',
		'=flat'
	);
} catch (RuntimeError $error) {
	echo $error::class, "\n";
}

?>
--EXPECT--
OrderRejected
