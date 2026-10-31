--TEST--
A RuntimeError subclass still reaches the host as its own class under large arguments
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

function makeSandbox(): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 64 * 1024 * 1024)));
	$sandbox->registerLibrary('host', [
		'reject' => static function (mixed $payload): never {
			throw new OrderRejected('rejected');
		},
	]);

	return $sandbox;
}

// (a) a script hands the callback a large table.
try {
	(void) makeSandbox()->eval('local t = {} for i = 1, 2000 do t[i] = i end host.reject(t)', '=a');
} catch (RuntimeError $error) {
	echo '(a) ', $error::class, "\n";
}

// (b) a host frame below the sandbox holds a large array argument.
function handle(array $request, Sandbox $sandbox): void
{
	(void) $sandbox->eval('host.reject(1)', '=b');
}

try {
	handle(range(1, 2000), makeSandbox());
} catch (RuntimeError $error) {
	echo '(b) ', $error::class, "\n";
}

?>
--EXPECT--
(a) OrderRejected
(b) OrderRejected
