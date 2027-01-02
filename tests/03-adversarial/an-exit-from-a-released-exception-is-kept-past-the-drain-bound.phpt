--TEST--
An exit() from the destructor of a released host exception is kept however many other exceptions are pending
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

// Close to the memory limit, a finaliser runs while a host exception is being
// turned into an error value. Its first host call takes that exception, and its
// second leaves a chain of throwing destructors pending, longer than the number of
// exceptions the extension drops in one go. The original's destructor calls
// exit(), so the request must end there: no host code after eval() may run.
// The host call after it drops what is left of the chain; PHP itself lets a throwing
// destructor replace an exit() when both run in one release.
const CHAIN_LENGTH = 35;

final class Chained extends RuntimeError
{
	public function __construct(private int $left, string $message)
	{
		parent::__construct($message);
	}

	public function __destruct()
	{
		if ($this->left > 0) {
			throw new Chained($this->left - 1, 'chained');
		}
	}
}

final class Original extends RuntimeError
{
	public function __destruct()
	{
		echo "exit() called\n";
		exit(0);
	}
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true),
	limits: new Limits(memoryBytes: 4 << 20, cpuSeconds: 10.0, maxStringLength: 4 << 20),
));
$sandbox->registerLibrary('host', [
	'fail' => static function (): never {
		throw new Original('original ' . str_repeat('m', 1000000));
	},
	'take' => static function (): void {
	},
	'chain' => static function (): never {
		throw new Chained(CHAIN_LENGTH, str_repeat('c', 1000000));
	},
]);
$sandbox->setGlobal('pad', str_repeat('p', (4 << 20) - $sandbox->stats()->memoryBytes - 400000));

register_shutdown_function(static function (): void {
	echo "shutdown\n";
});

try {
	(void) $sandbox->eval(<<<'LUA'
		setmetatable({}, {__gc = function() pcall(host.take) pcall(host.chain) end})
		local ok, err = pcall(host.fail)
		pcall(host.take)
		return ok
		LUA);
	echo "eval() returned\n";
} catch (Throwable $thrown) {
	echo $thrown::class, "\n";
}

echo "host code after the exit ran\n";

?>
--EXPECT--
exit() called
shutdown
