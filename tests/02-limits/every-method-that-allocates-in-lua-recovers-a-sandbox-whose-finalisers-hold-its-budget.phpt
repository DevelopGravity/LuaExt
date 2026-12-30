--TEST--
Every method that allocates in the interpreter first runs the finalisers that hold the budget, so no call needs an eval() before it
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\ClosedSandboxError;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// One long host callback makes tables with finalisers that cannot run while it is open; the
// call ends in MemoryLimitError with the finalisers' objects holding the budget. A host that
// then calls a method other than eval() (setGlobal before the next request, say) has no call
// that would recover the sandbox: each method that allocates in the interpreter runs the
// waiting finalisers itself, under the same rule as a call, before it reads the interpreter.

const LIMIT = 2 * 1024 * 1024;
const UNREGISTERED = 'registered_under_a_long_name_' . 'uuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuu';

final class Doorstop
{
	public static ?Sandbox $sandbox = null;
	public static string $behaviour = 'quiet';

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		switch (self::$behaviour) {
			case 'throw':
				throw new LogicException('from the destructor');
			case 'close':
				self::$sandbox?->close();
				break;
		}
	}
}

final class Greeter
{
	public function hello(): string { return 'hello'; }
	public function a1(): int { return 1; }
	public function a2(): int { return 2; }
	public function a3(): int { return 3; }
	public function a4(): int { return 4; }
	public function a5(): int { return 5; }
	public function a6(): int { return 6; }
	public function a7(): int { return 7; }
	public function a8(): int { return 8; }
}

$source = 'final class Wide { #[\\DevelopGravity\\LuaExt\\LuaMethod] public function __construct() {}';

for ($i = 1; $i <= 60; $i++) {
	$source .= ' #[\\DevelopGravity\\LuaExt\\LuaMethod] public function method' . $i . '(): int { return ' . $i . '; }';
}

eval($source . ' }');

const GREETER_METHODS = ['hello', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'a7', 'a8'];

/** A table of functions for registerLibrary(), enough of them to need memory. */
function library(): array
{
	$functions = [];

	for ($i = 1; $i <= 12; $i++) {
		$functions['function' . $i] = static fn() => 1;
	}

	return $functions;
}

$build = static function (string $behaviour = 'quiet', bool $withProxy = false): Sandbox {
	Doorstop::$behaviour = 'quiet';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true, require: true, dumpBytecode: true),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, memoryBytes: LIMIT),
	));
	Doorstop::$sandbox = $sandbox;
	$sandbox->registerClass(Doorstop::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'failBig' => static fn() => throw new RuntimeError(str_repeat('m', 1_700_000)),
	]);
	$sandbox->setGlobal('N', 100000);
	$constants = '';

	for ($i = 0; $i < 300; $i++) {
		$constants .= 'x = "constant number ' . $i . '"; ';
	}

	$GLOBALS['handle'] = $sandbox->eval('return function() local x; ' . $constants . ' return 1 end')[0];
	$sandbox->registerLibrary(UNREGISTERED, ['one' => static fn() => 1]);

	try {
		(void) $sandbox->eval($withProxy
			? <<<'LUA'
				host.times(1, function()
					pcall(host.failBig)
					do local doorstop = Doorstop.new() end
					setmetatable({}, {__gc = function() end})
					collectgarbage()
					LIVE = {}
					for i = 1, 45 do LIVE[i] = string.rep('x', 9000) end
				end)
				LUA
			: 'local mt = {__gc = function() end} host.times(N, function() for i = 1, 20 do setmetatable({}, mt) end end)');
	} catch (MemoryLimitError) {
	}

	Doorstop::$behaviour = $behaviour;

	return $sandbox;
};

/** Runs `$action` on a sandbox in that state, with no eval() before it. */
$row = static function (string $name, callable $action) use ($build): void {
	$sandbox = $build();

	try {
		$result = $action($sandbox);
		echo $name, ': ', $result, "\n";
	} catch (Throwable $thrown) {
		echo $name, ': ', $thrown::class, "\n";
	}

	$sandbox->close();
};

$row('getGlobal', static fn(Sandbox $sandbox) => count($sandbox->getGlobal('host')));
$row('setGlobal', static function (Sandbox $sandbox) { $sandbox->setGlobal('G', str_repeat('x', 8000)); return strlen($sandbox->getGlobal('G')); });
$row('wrapCallable', static fn(Sandbox $sandbox) => $sandbox->wrapCallable(static fn() => 1, str_repeat('n', 5000))::class);
$row('registerLibrary', static function (Sandbox $sandbox) { $sandbox->registerLibrary('lib', library()); return json_encode($sandbox->eval('return lib.function12()')); });
$row('registerObject', static function (Sandbox $sandbox) { $sandbox->registerObject('greeter', new Greeter(), GREETER_METHODS); return json_encode($sandbox->eval('return greeter.hello()')); });
$row('registerClass', static function (Sandbox $sandbox) { $sandbox->registerClass(Wide::class, null, null, null); return json_encode($sandbox->eval('return type(Wide.new)')); });
$row('unregister', static function (Sandbox $sandbox) { $sandbox->unregister(UNREGISTERED); return json_encode($sandbox->eval('return ' . UNREGISTERED . ' == nil')); });
$row('preloadModule', static function (Sandbox $sandbox) { $sandbox->preloadModule(str_repeat('m', 60), static fn() => 1); return 'ok'; });
$row('LuaFunction::dump', static fn(Sandbox $sandbox) => $GLOBALS['handle']->dump() !== '' ? 'bytes' : 'empty');
$row('LuaFunction::call', static fn(Sandbox $sandbox) => json_encode($GLOBALS['handle']->call()));

echo "-- a destructor that closes the sandbox during the recovery\n";

foreach (['setGlobal' => static fn(Sandbox $sandbox) => $sandbox->setGlobal('G', str_repeat('x', 8000)),
		  'registerLibrary' => static fn(Sandbox $sandbox) => $sandbox->registerLibrary('lib', library())] as $name => $action) {
	$sandbox = $build('close', true);

	try {
		$action($sandbox);
		echo $name, ": went on\n";
	} catch (Throwable $thrown) {
		echo $name, ': ', $thrown::class, '; closed: ', var_export($sandbox->isClosed(), true), "\n";
	}
}

echo "-- a destructor that throws during the recovery\n";
$sandbox = $build('throw', true);

try {
	$sandbox->setGlobal('G', str_repeat('x', 8000));
	echo "went on\n";
} catch (Throwable $thrown) {
	echo $thrown::class, ': ', $thrown->getMessage(), "\n";
}

Doorstop::$behaviour = 'quiet';
echo 'the next call: ', json_encode($sandbox->eval('return G == nil')), "\n";
?>
--EXPECT--
getGlobal: 2
setGlobal: 8000
wrapCallable: DevelopGravity\LuaExt\LuaFunction
registerLibrary: [1]
registerObject: ["hello"]
registerClass: ["function"]
unregister: [true]
preloadModule: ok
LuaFunction::dump: bytes
LuaFunction::call: [1]
-- a destructor that closes the sandbox during the recovery
setGlobal: DevelopGravity\LuaExt\Exception\ClosedSandboxError; closed: true
registerLibrary: DevelopGravity\LuaExt\Exception\ClosedSandboxError; closed: true
-- a destructor that throws during the recovery
LogicException: from the destructor
the next call: [true]
