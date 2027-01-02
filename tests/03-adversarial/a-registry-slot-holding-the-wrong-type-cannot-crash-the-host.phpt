--TEST--
A registry slot the extension reads as a table, holding any other type, makes an operation refuse and never makes the host follow it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Held
{
	#[LuaMethod]
	public function id(): int { return 1; }
}

final class Other
{
	#[LuaMethod]
	public static function make(): Other { return new Other(); }
}

// A script with debugMutate can put anything in any slot of the registry. For
// each slot the extension reads as a table and each type a script can put
// there, every host operation and every script operation that reads the slot
// is run: each either works or is refused with an exception or a Lua error,
// and the sandbox closes afterwards. Nothing may crash, and the table is the
// control: it must behave as before.
$choices = [
	'nil' => 'nil',
	'number' => '5',
	'string' => '"xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"',
	'boolean' => 'true',
	'light userdata' => 'light',
	'full userdata' => 'full',
	'another table' => '{}',
];

// slot name => [the Lua expression of its registry key, a seed script that
// leaves the slot in a state worth corrupting, the capability set, the
// operations to run afterwards as [label, callable or script]].
function sandboxFor(string $slot): Sandbox
{
	$hooks = $slot === 'hook table';
	$filesystem = new MemoryFileSystem();
	$filesystem->files['/seed.txt'] = 'contents';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(
			debugMutate: true,
			debugIntrospect: true,
			debugHooks: $hooks,
			vfs: true,
			vfsWrite: true,
		),
		limits: $hooks ? new Limits(cpuSeconds: null, wallClockSeconds: null) : new Limits(cpuSeconds: 20.0),
		filesystem: $filesystem,
	));
	$sandbox->registerClass(Held::class);
	$sandbox->setGlobal('held', new Held());
	$sandbox->registerLibrary('claimed', ['f' => static fn (): int => 1]);

	return $sandbox;
}

$prelude = <<<'LUA'
	local registry = debug.getregistry()
	local light, full = nil, held
	for key in next, registry do
		if type(key) == "userdata" then light = key end
	end
LUA;

$slots = [
	'globals table' => [
		'seed' => 'registry[2] = %s',
		'script' => [
			'a constant' => 'return 1',
			'a global read' => 'return type(x)',
			'a global write' => 'x = 1 return 1',
			'a local function' => 'local function f() return 2 end return f()',
		],
	],
	'buffer box metatable' => [
		'seed' => 'registry["_UBOX*"] = %s',
		'script' => [
			'a long string' => 'local parts = {} for i = 1, 600 do parts[i] = "abcdefghij" end return #table.concat(parts)',
			'string.rep' => 'return #string.rep("ab", 5000, ",")',
			'string.format' => 'return #string.format("%s", string.rep("z", 20000))',
		],
	],
	'file metatable' => [
		'seed' => 'local probe = assert(io.open("/probe.txt", "w")) local file_metatable = debug.getmetatable(probe) probe:close() for key, value in next, registry do if value == file_metatable then registry[key] = %s end end',
		'script' => [
			'io.open for reading' => 'local file, message = io.open("/seed.txt", "r") return type(file)',
			'io.open for writing' => 'local file, message = io.open("/new.txt", "w") return type(file)',
			'io.lines' => 'local ok = pcall(function() for line in io.lines("/seed.txt") do end end) return ok',
			'io.open again' => 'local a = io.open("/a.txt", "w") local b = io.open("/b.txt", "w") return type(b)',
		],
	],
	'hook table' => [
		'seed' => 'debug.sethook(function() end, "l") registry._HOOKKEY = %s',
		'script' => [
			'lines under a hook' => "local a = 1\nlocal b = 2\nlocal c = a + b\nreturn c",
			'gethook' => 'local fn, mask = debug.gethook() return type(fn), mask',
			'sethook again' => 'debug.sethook(function() end, "l") local a = 1 return a',
			'a coroutine' => 'local co = coroutine.wrap(function() local a = 1 coroutine.yield(a) end) return co()',
			'clear' => 'debug.sethook() return 1',
		],
	],
];

$attempt = static function (callable $operation): string {
	try {
		$operation();
		return 'ok';
	} catch (Throwable $throwable) {
		return basename(str_replace('\\', '/', $throwable::class));
	}
};

foreach ($slots as $slot => $definition) {
	foreach ($choices as $label => $value) {
		$sandbox = sandboxFor($slot);
		$outcomes = [];
		$seed = $prelude . "\n" . sprintf($definition['seed'], $value);
		$outcomes['corrupt'] = $attempt(fn () => $sandbox->eval($seed));

		foreach ($definition['script'] as $name => $script) {
			$outcomes[$name] = $attempt(fn () => $sandbox->eval($script));
		}

		if ($slot === 'globals table') {
			// Every host operation that writes through the table.
			$outcomes['registerClass'] = $attempt(fn () => $sandbox->registerClass(Other::class));
			$outcomes['registerLibrary'] = $attempt(fn () => $sandbox->registerLibrary('lib', ['f' => static fn (): int => 1]));
			$outcomes['setGlobal'] = $attempt(fn () => $sandbox->setGlobal('plain', 1));
			$outcomes['setGlobal dotted'] = $attempt(fn () => $sandbox->setGlobal('dotted.name', 1));
			$outcomes['getGlobal'] = $attempt(fn () => $sandbox->getGlobal('held'));
			$outcomes['getGlobal dotted'] = $attempt(fn () => $sandbox->getGlobal('dotted.name'));
			$outcomes['unregister'] = $attempt(fn () => $sandbox->unregister('claimed'));
			$outcomes['callGlobal'] = $attempt(fn () => $sandbox->call('type', 1));
		}

		$outcomes['stats'] = $attempt(fn () => $sandbox->stats());
		$outcomes['close'] = $attempt(fn () => $sandbox->close());

		printf("%s / %s:", $slot, $label);
		foreach ($outcomes as $name => $outcome) {
			printf(" %s=%s", $name, $outcome);
		}
		echo "\n";
	}
}

echo "survived\n";

?>
--EXPECT--
globals table / nil: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / number: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / string: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / boolean: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / light userdata: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / full userdata: corrupt=ok a constant=RuntimeError a global read=RuntimeError a global write=RuntimeError a local function=RuntimeError registerClass=RuntimeError registerLibrary=RuntimeError setGlobal=RuntimeError setGlobal dotted=RuntimeError getGlobal=RuntimeError getGlobal dotted=RuntimeError unregister=RuntimeError callGlobal=RuntimeError stats=ok close=ok
globals table / another table: corrupt=ok a constant=ok a global read=RuntimeError a global write=ok a local function=ok registerClass=ok registerLibrary=ok setGlobal=ok setGlobal dotted=ok getGlobal=ok getGlobal dotted=ok unregister=ok callGlobal=RuntimeError stats=ok close=ok
buffer box metatable / nil: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / number: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / string: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / boolean: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / light userdata: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / full userdata: corrupt=ok a long string=ok string.rep=ok string.format=ok stats=ok close=ok
buffer box metatable / another table: corrupt=ok a long string=RuntimeError string.rep=RuntimeError string.format=RuntimeError stats=ok close=ok
file metatable / nil: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / number: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / string: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / boolean: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / light userdata: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / full userdata: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
file metatable / another table: corrupt=ok io.open for reading=ok io.open for writing=ok io.lines=ok io.open again=ok stats=ok close=ok
hook table / nil: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / number: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / string: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / boolean: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / light userdata: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / full userdata: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
hook table / another table: corrupt=ok lines under a hook=ok gethook=ok sethook again=ok a coroutine=ok clear=ok stats=ok close=ok
survived
