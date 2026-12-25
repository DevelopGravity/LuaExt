--TEST--
debug.getinfo and debug.getlocal give a script nothing of a C frame, so an internal trampoline cannot be caught and replayed
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The function that pushes a host callback's result runs under lua_pcall and
 * trusts its arguments. A finaliser the collector runs during that conversion
 * has that frame as its caller, so what getinfo(2, "f") returns for it must not
 * be the trampoline: a script that kept it and called it later would be calling
 * internal code with arguments of its own choosing. Finalisers fire on a
 * collector step, so the garbage is built and the collector tuned to make one
 * land inside the conversion; the assertions are on what the script is given,
 * not on how often the step landed there.
 */
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: Capabilities::untrusted()->with(debugIntrospect: true, gcControl: true),
	// Not about time: a slow runner must not end the script first.
	limits: new Limits(cpuSeconds: null, wallClockSeconds: 60.0),
));

$sandbox->registerLibrary('host', [
	'big' => static fn (): array => array_fill(0, 200000, 'abcdefgh'),
]);

$result = $sandbox->eval(<<<'LUA'
	stash = nil
	leaked_local = false
	local finalisers = 0
	local keep = {}
	for i = 1, 300 do
		keep[i] = setmetatable({}, {__gc = function()
			finalisers = finalisers + 1
			local info = debug.getinfo(2, "f")
			if info and info.func and info.func ~= collectgarbage and not stash then
				if debug.getinfo(info.func, "S").what == "C" then stash = info.func end
			end
			if debug.getlocal(2, 1) ~= nil then leaked_local = true end
		end})
	end
	collectgarbage('incremental', 100, 400)
	keep = nil
	for round = 1, 20 do local converted = host.big() end
	return type(stash), leaked_local, finalisers > 0
LUA, '=catch');
printf("stashed a C function: %s\n", $result[0]);
printf("read a C frame's slot: %s\n", var_export($result[1], true));
printf("finalisers ran: %s\n", var_export($result[2], true));

// Replaying whatever was caught: with nothing caught this is a plain nil call.
$replay = $sandbox->eval('return pcall(stash, nil, nil)', '=replay');
printf("replay: %s %s\n", var_export($replay[0], true), $replay[1]);

// The same view from a coroutine, and from a function named by value.
$views = $sandbox->eval(<<<'LUA'
	local co = coroutine.create(function() coroutine.yield() end)
	coroutine.resume(co)
	local function here() return debug.getinfo(1, "f").func == here end
	return debug.getinfo(co, 0, "f").func == nil,
		debug.getinfo(co, 0, "S").what,
		debug.getlocal(co, 0, 1) == nil,
		debug.getinfo(print, "f").func == print,
		debug.getinfo(1, "f").func ~= nil,
		debug.getinfo(0, "f").func == nil,
		debug.getinfo(0, "S").what,
		debug.getinfo(-1, "f") == nil,
		debug.getinfo(2^40, "f") == nil
LUA, '=views');
foreach ($views as $index => $view) {
	printf("view %d: %s\n", $index, var_export($view, true));
}

// getlocal still works on a Lua frame, at the level the script counts.
$locals = $sandbox->eval(<<<'LUA'
	local marker = "mine"
	local name, value = debug.getlocal(1, 1)
	return name, value
LUA, '=locals');
printf("local: %s = %s\n", $locals[0], $locals[1]);

$sandbox->close();
?>
--EXPECT--
stashed a C function: nil
read a C frame's slot: false
finalisers ran: true
replay: false attempt to call a nil value
view 0: true
view 1: 'C'
view 2: true
view 3: true
view 4: true
view 5: true
view 6: 'C'
view 7: true
view 8: true
local: marker = mine
