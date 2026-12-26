--TEST--
A coroutine cannot close itself from a finaliser or a sort comparator
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// From __gc the self-close needed no host callback at all and left the
// collector flagged as inside a finaliser for the life of the sandbox.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 64 * 1024 * 1024, cpuSeconds: 10.0, wallClockSeconds: 30.0)));

$result = $sandbox->eval(<<<'LUA'
	local start = collectgarbage("count")
	setmetatable({}, {__gc = function() coroutine.close() end})
	coroutine.wrap(function() collectgarbage() end)()
	local running = collectgarbage("isrunning")
	for i = 1, 20 do local junk = string.rep("y", 1024 * 1024) .. i end
	collectgarbage()
	local grown = collectgarbage("count") - start
	return running, grown < 2 * 1024
LUA);
echo 'after a finaliser: ', json_encode($result), "\n";

// A later call on the same sandbox is unaffected.
$later = $sandbox->eval('for i = 1, 20 do local junk = string.rep("y", 1024 * 1024) .. i end return "ok"');
echo 'later call: ', $later[0], "\n";

$sandbox->close();

$sandbox = new Sandbox(new SandboxConfig());
$result = $sandbox->eval(<<<'LUA'
	local co = coroutine.create(function()
		local items = {3, 1, 2}
		local ok, message = pcall(table.sort, items, function(a, b)
			coroutine.close()
			return a < b
		end)
		return ok, message
	end)
	return coroutine.resume(co)
LUA);
echo 'comparator: ', json_encode($result), "\n";
$sandbox->close();

?>
--EXPECT--
after a finaliser: [true,true]
later call: ok
comparator: [true,false,"(eval):4: cannot close self when non-yieldable"]
