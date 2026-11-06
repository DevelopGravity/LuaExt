--TEST--
debug.getinfo and debug.getlocal name themselves and the script position in a bad-argument error, and validate every argument before looking at the frame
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

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: Capabilities::untrusted()->with(debugIntrospect: true),
	limits: new Limits(cpuSeconds: null),
));

$result = $sandbox->eval(<<<'LUA'
	local report = {}
	local function note(label, ok, message) report[#report + 1] = label .. ": " .. tostring(ok) .. " " .. tostring(message) end
	note("invalid option", pcall(debug.getinfo, 1, "X"))
	note("redirect option", pcall(debug.getinfo, 1, ">S"))
	note("invalid option, script call", pcall(function() return debug.getinfo(1, "X") end))
	note("'>' option", pcall(function() return debug.getinfo(1, ">") end))
	note("getlocal level", pcall(function() return debug.getlocal(100, 1) end))
	note("getlocal no slot", pcall(function() return debug.getlocal(1) end))
	note("getlocal no slot, direct", pcall(debug.getlocal, 1))
	note("getinfo no level", pcall(function() return debug.getinfo() end))
	note("getinfo bad level", pcall(function() return debug.getinfo("x") end))
	note("getlocal c frame no slot", pcall(function() return debug.getlocal(0) end))
	return table.concat(report, "\n")
LUA, '=probe');
echo $result[0], "\n";
?>
--EXPECT--
invalid option: false bad argument #2 to '?' (invalid option)
redirect option: false bad argument #2 to '?' (invalid option '>')
invalid option, script call: false probe:5: bad argument #2 to 'getinfo' (invalid option)
'>' option: false probe:6: bad argument #2 to 'getinfo' (invalid option '>')
getlocal level: false probe:7: bad argument #1 to 'getlocal' (level out of range)
getlocal no slot: false probe:8: bad argument #2 to 'getlocal' (number expected, got no value)
getlocal no slot, direct: false bad argument #2 to '?' (number expected, got no value)
getinfo no level: false probe:10: bad argument #1 to 'getinfo' (number expected, got no value)
getinfo bad level: false probe:11: bad argument #1 to 'getinfo' (number expected, got string)
getlocal c frame no slot: false probe:12: bad argument #2 to 'getlocal' (number expected, got no value)
