--TEST--
debug.getinfo and debug.getlocal treat a level outside int range as out of range on any thread, never as the frame it would wrap to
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
 * A level is an int in the C API. A script-supplied one that is narrowed with a
 * cast lands on a real frame (2^32 + k is frame k), and for a thread other than
 * the running one that frame can be a C function's. Every such level must be
 * answered exactly as an out-of-range one is.
 */
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: Capabilities::untrusted()->with(debugIntrospect: true),
	limits: new Limits(cpuSeconds: null),
));

$result = $sandbox->eval(<<<'LUA'
	local report = {}
	local main = coroutine.running()
	local suspended = coroutine.create(function() coroutine.yield() end)
	coroutine.resume(suspended)

	local function describe(label, thread)
		for _, level in ipairs({1 << 32, (1 << 32) + 1, (1 << 32) + 2, 1 << 31, -1, -(1 << 32), math.mininteger, math.maxinteger}) do
			local info = thread and debug.getinfo(thread, level, "fS") or debug.getinfo(level, "fS")
			local ok, name = pcall(function()
				if thread then return debug.getlocal(thread, level, 1) end
				return debug.getlocal(level, 1)
			end)
			report[#report + 1] = string.format("%s %s: getinfo=%s getlocal=%s", label, tostring(level),
				tostring(info), ok and tostring(name) or "raised")
		end
	end

	describe("running", nil)
	describe("suspended", suspended)
	describe("self", main)

	-- Seen from inside a coroutine, the resumer is a thread that is not running.
	local inner = coroutine.wrap(function()
		local cframes, exposed = 0, 0
		for level = 0, 8 do
			local info = debug.getinfo(main, level, "fS")
			if info and info.what == "C" then
				cframes = cframes + 1
				if info.func ~= nil or debug.getlocal(main, level, 1) ~= nil then exposed = exposed + 1 end
			end
		end
		return cframes > 0, exposed
	end)
	local sawC, exposed = inner()
	report[#report + 1] = "resumer C frames seen: " .. tostring(sawC) .. " exposed: " .. tostring(exposed)
	return table.concat(report, "\n")
LUA, '=levels');
echo $result[0], "\n";
?>
--EXPECT--
running 4294967296: getinfo=nil getlocal=raised
running 4294967297: getinfo=nil getlocal=raised
running 4294967298: getinfo=nil getlocal=raised
running 2147483648: getinfo=nil getlocal=raised
running -1: getinfo=nil getlocal=raised
running -4294967296: getinfo=nil getlocal=raised
running -9223372036854775808: getinfo=nil getlocal=raised
running 9223372036854775807: getinfo=nil getlocal=raised
suspended 4294967296: getinfo=nil getlocal=raised
suspended 4294967297: getinfo=nil getlocal=raised
suspended 4294967298: getinfo=nil getlocal=raised
suspended 2147483648: getinfo=nil getlocal=raised
suspended -1: getinfo=nil getlocal=raised
suspended -4294967296: getinfo=nil getlocal=raised
suspended -9223372036854775808: getinfo=nil getlocal=raised
suspended 9223372036854775807: getinfo=nil getlocal=raised
self 4294967296: getinfo=nil getlocal=raised
self 4294967297: getinfo=nil getlocal=raised
self 4294967298: getinfo=nil getlocal=raised
self 2147483648: getinfo=nil getlocal=raised
self -1: getinfo=nil getlocal=raised
self -4294967296: getinfo=nil getlocal=raised
self -9223372036854775808: getinfo=nil getlocal=raised
self 9223372036854775807: getinfo=nil getlocal=raised
resumer C frames seen: true exposed: 0
