--TEST--
A finaliser in a coroutine cannot obtain an extension-internal function by reading the resuming thread's C frames with a wrapping level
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
 * A finaliser has the C frames that led to the collector under it. From a
 * coroutine it reads that stack as another thread, at a level that is 2^32 plus a
 * real one. Whatever it returns for those levels is checked for a function, or
 * for a slot of the frame, that the script could not already name. Finalisers
 * wait while a host callback's result is converted, so the script collects once
 * itself to be sure they run.
 */
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: Capabilities::trusted()->with(vfs: false, vfsWrite: false),
	// Not about time: a slow runner must not end the script first.
	limits: new Limits(cpuSeconds: null, wallClockSeconds: 60.0),
));

$sandbox->registerLibrary('host', [
	'big' => static fn (): array => array_fill(0, 200000, 'abcdefgh'),
]);

$result = $sandbox->eval(<<<'LUA'
	local main = coroutine.running()
	stash, first, second = nil, nil, nil
	local finalisers = 0
	local keep = {}
	for i = 1, 300 do
		keep[i] = setmetatable({}, {__gc = function()
			finalisers = finalisers + 1
			if stash then return end
			local co = coroutine.create(function()
				for level = 1, 6 do
					local info = debug.getinfo(main, (1 << 32) + level, "fS")
					if info and info.what == "C" and info.func ~= nil
						and info.func ~= coroutine.resume and info.func ~= collectgarbage then
						local _, a = debug.getlocal(main, (1 << 32) + level, 1)
						local _, b = debug.getlocal(main, (1 << 32) + level, 2)
						return info.func, a, b
					end
				end
			end)
			local ok, func, a, b = coroutine.resume(co)
			if ok and func then stash, first, second = func, a, b end
		end})
	end
	collectgarbage('incremental', 100, 400)
	keep = nil
	for round = 1, 20 do local converted = host.big() end
	collectgarbage()
	return type(stash), type(first), type(second), finalisers > 0
LUA, '=exploit');
printf("caught a function: %s, first slot: %s, second slot: %s, finalisers ran: %s\n",
	$result[0], $result[1], $result[2], var_export($result[3], true));

$replay = $sandbox->eval('return pcall(stash, first, second)', '=replay');
printf("replay: %s %s\n", var_export($replay[0], true), $replay[1]);

$sandbox->close();
?>
--EXPECT--
caught a function: nil, first slot: nil, second slot: nil, finalisers ran: true
replay: false attempt to call a nil value
