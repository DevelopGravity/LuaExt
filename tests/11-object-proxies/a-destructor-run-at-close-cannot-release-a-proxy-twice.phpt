--TEST--
Destructors run for finaliser-less proxies at close may re-enter, throw or exit without a second release
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Reentrant
{
	public static ?Sandbox $sandbox = null;
	public static int $destructed = 0;
	public static string $mode = 'close';

	#[LuaMethod]
	public static function make(): Reentrant { return new Reentrant(); }

	public function __destruct()
	{
		self::$destructed++;

		switch (self::$mode) {
			case 'close':
				self::$sandbox?->close();
				break;
			case 'throw':
				throw new RuntimeException('from destructor ' . self::$destructed);
			case 'exit':
				echo "exiting at destructor ", self::$destructed, "\n";
				exit(0);
		}
	}
}

// Three proxies, none finalisable: the sandbox's list is all that holds them.
function build(string $mode): Sandbox
{
	Reentrant::$mode = $mode;
	Reentrant::$destructed = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true),
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Reentrant::class);
	Reentrant::$sandbox = $sandbox;
	(void) $sandbox->eval(<<<'LUA'
		debug.getmetatable(Reentrant.make()).__gc = nil
		kept = { Reentrant.make(), Reentrant.make(), Reentrant.make() }
		kept = nil
		collectgarbage() collectgarbage()
	LUA);
	echo "live=", $sandbox->stats()->liveObjectProxies, "\n";

	return $sandbox;
}

$sandbox = build('close');
$sandbox->close();
echo "close: destructed=", Reentrant::$destructed, "\n";

$sandbox = build('throw');
try {
	$sandbox->close();
	echo "close returned\n";
} catch (RuntimeException $caught) {
	echo "threw: ", $caught->getMessage(), "\n";
}
echo "throw: destructed=", Reentrant::$destructed, "\n";

// exit() inside a destructor unwinds rather than longjmping, so the loop goes
// on: every object is destructed exactly once, never a fifth time.
$sandbox = build('exit');
register_shutdown_function(static function (): void {
	echo "shutdown: destructed=", Reentrant::$destructed, "\n";
});
$sandbox->close();
echo "not reached\n";

?>
--EXPECT--
live=4
close: destructed=4
live=4
threw: from destructor 4
throw: destructed=4
live=4
exiting at destructor 1
exiting at destructor 2
exiting at destructor 3
exiting at destructor 4
shutdown: destructed=4
