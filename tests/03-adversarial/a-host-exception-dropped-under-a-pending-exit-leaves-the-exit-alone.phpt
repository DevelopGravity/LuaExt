--TEST--
The last reference to a host exception being raised is not dropped under a pending exit(), so its destructor cannot cancel it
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

// A host function throws, and while its exception is turned into an error a
// finaliser of the script's takes it (it calls the same failing function) and
// then calls exit(). The extension's own reference is then the last one, and its
// exception's destructor throws. Dropping that reference under the pending exit
// would let the destructor's exception replace the exit and the host's code after
// eval() would go on running. The reference must wait until the exit has run.
final class Throwing extends RuntimeError
{
	public static bool $throw = true;

	public function __destruct()
	{
		if (self::$throw) {
			echo "destructor throws\n";
			throw new LogicException('from the destructor');
		}
	}
}

// By the time the engine releases what the exit left behind, the request is over.
register_shutdown_function(static function (): void {
	Throwing::$throw = false;
	echo "shutdown\n";
});

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true),
	limits: new Limits(memoryBytes: 4 << 20, cpuSeconds: 10.0, maxStringLength: 4 << 20),
));
$sandbox->registerLibrary('host', [
	'fail' => static function (): never {
		throw new Throwing('original ' . str_repeat('m', 1000000));
	},
	'note' => static function (): void {},
	'exit' => static function (): void {
		echo "exit called\n";
		exit;
	},
]);
$sandbox->setGlobal('pad', str_repeat('p', (4 << 20) - $sandbox->stats()->memoryBytes - 400000));

try {
	(void) $sandbox->eval(<<<'LUA'
		setmetatable({}, {__gc = function() pcall(host.note) pcall(host.exit) end})
		local ok, err = pcall(host.fail)
		return "the script went on"
		LUA);
	echo "eval returned\n";
} catch (Throwable $thrown) {
	echo get_class($thrown), "\n";
}

echo "host code after eval ran\n";

?>
--EXPECT--
exit called
shutdown
