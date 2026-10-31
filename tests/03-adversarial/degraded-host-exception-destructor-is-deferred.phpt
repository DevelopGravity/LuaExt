--TEST--
A degraded host exception's destructor runs after the script, never inside the raise
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A message larger than the whole budget forces the degrade path, which drops
// the exception object. Its destructor throws; running it inside the raise
// left that exception pending while the script carried on, so the next host
// call never ran. It is now deferred to the end of the eval.

final class Noisy extends RuntimeError
{
	public function __destruct()
	{
		echo "destructor\n";
		throw new LogicException('from destructor');
	}
}

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$big = str_repeat('z', 5 * 1024 * 1024);
$sandbox->registerLibrary('host', [
	'fail' => static function () use ($big): never {
		throw new Noisy($big);
	},
	'ok' => static function (): int {
		echo "ok ran\n";

		return 7;
	},
]);

try {
	(void) $sandbox->eval('local caught = pcall(host.fail) return host.ok()', '=noisy');
	echo "no exception\n";
} catch (Throwable $thrown) {
	echo get_class($thrown), ': ', $thrown->getMessage(), "\n";
}

var_dump($sandbox->eval('return 1')[0]);

?>
--EXPECT--
ok ran
destructor
LogicException: from destructor
int(1)
