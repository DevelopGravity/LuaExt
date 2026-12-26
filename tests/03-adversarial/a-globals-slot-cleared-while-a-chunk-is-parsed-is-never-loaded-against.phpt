--TEST--
A reader that replaces the globals slot while a chunk is parsed gets a refusal, never a chunk with a bad _ENV
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The slot is checked where lua_load() uses it: the reader runs during the
// parse, so a check made before the call would still pass. The reader replaces
// the slot on its last call; the load must answer nil and a message, the chunk
// must never exist, and once the slot is put back everything works.
$values = ['nil' => 'nil', 'number' => '5', 'string' => '"text"', 'light userdata' => 'light'];

foreach ($values as $label => $value) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, compileAtRuntime: true),
		limits: new Limits(cpuSeconds: 20.0),
	));

	$result = $sandbox->eval(<<<LUA
		local registry = debug.getregistry()
		local light
		for key in next, registry do
			if type(key) == "userdata" then light = key end
		end
		local globals = registry[2]
		local load_function, pcall_function, type_function = load, pcall, type
		local calls = 0
		local function reader()
			calls = calls + 1
			if calls == 1 then return "return 1" end
			registry[2] = $value
			return nil
		end
		local chunk, message = load_function(reader)
		registry[2] = globals
		return type_function(chunk), message
		LUA);

	printf("%s: %s | %s\n", $label, $result[0], $result[1]);
	var_dump($sandbox->eval('return 1 + 1')[0]);
	$sandbox->close();
}

echo "survived\n";

?>
--EXPECT--
nil: nil | the globals slot holds no table, so no chunk can be loaded
int(2)
number: nil | the globals slot holds no table, so no chunk can be loaded
int(2)
string: nil | the globals slot holds no table, so no chunk can be loaded
int(2)
light userdata: nil | the globals slot holds no table, so no chunk can be loaded
int(2)
survived
