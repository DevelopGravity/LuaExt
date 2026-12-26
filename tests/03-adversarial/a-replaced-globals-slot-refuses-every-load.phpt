--TEST--
With the globals slot replaced, every way of loading a chunk is refused instead of loading against a value that is not a table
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

final class Held
{
	#[LuaMethod]
	public function id(): int { return 1; }
}

// lua_load() copies the globals slot into the chunk's _ENV, and a build with
// the Lua API checker aborts when it is not a table. Host eval and compile,
// script load() and require() are each refused with an ordinary error, and the
// sandbox closes.
$attempt = static function (callable $operation): string {
	try {
		$operation();
		return 'ok';
	} catch (Throwable $throwable) {
		return basename(str_replace('\\', '/', $throwable::class));
	}
};

$values = ['nil' => 'nil', 'number' => '5', 'string' => '"text"', 'boolean' => 'true', 'light userdata' => 'light', 'full userdata' => 'held'];

foreach ($values as $label => $value) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, require: true, compileAtRuntime: true),
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->preloadModule('module', static fn (): int => 1);
	$sandbox->registerClass(Held::class);
	$sandbox->setGlobal('held', new Held());
	$outcomes = [];

	// Replace the slot, and while it is replaced try the script's own ways of
	// loading, through functions captured beforehand. load answers nil and a
	// message, require raises a catchable error. The slot is left replaced for the host operations.
	$script = <<<LUA
		local registry = debug.getregistry()
		local light, held = nil, held
		for key in next, registry do
			if type(key) == "userdata" then light = key end
		end
		local load_function, require_function = load, require
		registry[2] = $value
		local chunk = load_function("return 1")
		local loaded = chunk ~= nil
		local required = pcall(require_function, "module")
		return loaded, required
		LUA;

	try {
		$result = $sandbox->eval($script);
		$outcomes['script load'] = $result[0] === false ? 'refused' : 'LOADED';
		$outcomes['script require'] = $result[1] === false ? 'refused' : 'LOADED';
	} catch (Throwable $throwable) {
		$outcomes['script'] = basename(str_replace('\\', '/', $throwable::class));
	}

	$outcomes['eval'] = $attempt(fn () => $sandbox->eval('return 1'));
	$outcomes['compile'] = $attempt(fn () => $sandbox->compile('return 1'));
	$sandbox->close();

	printf("%s: %s\n", $label, implode(' ', array_map(fn ($name, $outcome) => "$name=$outcome", array_keys($outcomes), $outcomes)));
}

echo "survived\n";

?>
--EXPECT--
nil: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
number: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
string: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
boolean: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
light userdata: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
full userdata: script load=refused script require=refused eval=RuntimeError compile=RuntimeError
survived
