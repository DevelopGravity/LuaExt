--TEST--
A chain of throwing destructors that outlasts the drain bound, beside a throwing original, still ends in the exit it asks for
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Dropping an exception the extension cannot keep runs its destructor, and a
// destructor that throws leaves another exception pending, which is dropped in
// turn up to a bound. Here every destructor throws a new one and the last calls
// exit(). Close to the memory limit a finaliser of the script's runs a failing host
// call in the middle of all this. However the chain falls against the bound, the
// request must end by that exit(): nothing may read an exception that was freed on
// the way, and nothing may cancel the exit.
final class Original extends RuntimeError
{
	public function __destruct()
	{
		if (Chained::$left >= 0) {
			throw new LogicException('from the original');
		}
	}
}

final class Chained extends RuntimeError
{
	public static int $left = 0;

	public function __destruct()
	{
		if (self::$left > 0) {
			self::$left--;
			throw new Chained('chained');
		}

		if (self::$left === 0) {
			self::$left = -1;
			echo "exit() called\n";
			exit(0);
		}
	}
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true),
	limits: new Limits(memoryBytes: 4 << 20, cpuSeconds: 10.0, maxStringLength: 4 << 20),
));
$armed = false;
$sandbox->registerLibrary('host', [
	'fail' => static function () use (&$armed): never {
		if ($armed) {
			Chained::$left = 17;
		}

		throw new Chained('original ' . str_repeat('m', 1000000));
	},
	'plain' => static function (): never {
		throw new Original('plain ' . str_repeat('m', 1000000));
	},
	'arm' => static function () use (&$armed): void {
		$armed = true;
	},
]);
$sandbox->setGlobal('pad', str_repeat('p', (4 << 20) - $sandbox->stats()->memoryBytes - 400000));

try {
	(void) $sandbox->eval(<<<'LUA'
		local keep = {}
		local function make() return setmetatable({}, {__gc = function() pcall(host.fail) end}) end
		for i = 1, 5 do
			for j = 1, 3 do make() end
			host.arm()
			local ok, err = pcall(host.plain)
			keep[i] = err
		end
		LUA);
	echo "the script finished\n";
} catch (Throwable $thrown) {
	echo get_class($thrown), "\n";
}

?>
--EXPECT--
exit() called
