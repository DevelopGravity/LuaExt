--TEST--
A callable's box finalised by the script while its callback runs leaves the call and the sandbox sound
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The box of a callable is reachable by a script that took over the metatable's
// __gc: it replaces the finaliser with a Lua function that keeps the box, lets the
// closure and its box die in one collection while a finaliser of its own keeps the
// closure, and so holds both. It can then run the original finaliser on the box
// while the closure's callback is running, from a Lua function the callback calls.
// That releases the storage the call dispatched through. Nothing may read it
// afterwards: the call returns its value, and the sandbox goes on working.
$finalise = null;
$calls = 0;

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(debugMutate: true, debugIntrospect: true),
	limits: new Limits(cpuSeconds: 20.0),
));

$sandbox->registerLibrary('host', [
	'callback' => function () use (&$finalise, &$calls): int {
		$calls++;

		if ($finalise !== null) {
			(void) $finalise->call();
		}

		return 42;
	},
]);

$finalise = $sandbox->eval(<<<'LUA'
	local registry = debug.getregistry()
	local originals, saved = {}, {}

	for _, metatable in next, registry do
		if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then
			originals[metatable] = metatable.__gc
			metatable.__gc = function(box) saved[#saved + 1] = box end
		end
	end

	do
		local fn = host.callback
		host.callback = nil
		setmetatable({ fn = fn }, { __gc = function(holder) kept = holder.fn end })
	end

	collectgarbage() collectgarbage()

	return function()
		for _, box in ipairs(saved) do
			local original = originals[debug.getmetatable(box)]
			if original then original(box) original(box) end
		end
	end
	LUA)[0];

var_dump($sandbox->eval('return kept ~= nil')[0]);
var_dump($sandbox->eval('return kept()')[0]);

// The storage is gone now: the closure refuses, with an error the host sees.
try {
	(void) $sandbox->eval('return kept()');
	echo "called again\n";
} catch (HostAbortError $error) {
	echo "refused: ", $error->getMessage(), "\n";
}

var_dump($calls);
var_dump($sandbox->eval('return 1 + 1')[0]);
$sandbox->close();

?>
--EXPECT--
bool(true)
int(42)
refused: A host callback was invoked after its storage was released
int(1)
int(2)
