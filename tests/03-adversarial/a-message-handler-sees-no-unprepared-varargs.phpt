--TEST--
A message handler running after a stack overflow while a vararg function is set up cannot read unprepared varargs
--EXTENSIONS--
luaext
--INI--
max_execution_time=300
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The stack overflow is raised while the function's hidden arguments are being
 * moved, so the handler sees the call before its varargs exist. A negative
 * index into debug.getlocal reads the vararg slots and must find none rather
 * than stale stack memory. The depth that overflows depends on the build, so
 * the script measures it, and tries a range of distances from the limit to land
 * on the failing moment; the test reports only how many handler calls saw the
 * overflow message, never the sizes.
 */

$sandbox = new Sandbox(new SandboxConfig(
    capabilities: Capabilities::trusted()->with(vfs: false, vfsWrite: false),
    limits: (new Limits())->with(memoryBytes: 256 * 1024 * 1024, cpuSeconds: 120.0, wallClockSeconds: 120.0),
));

$result = $sandbox->eval(<<<'LUA'
    local i, j = 1, (1 << 22)
    while j - i > 1 do
        local m = (i + j) // 2
        if pcall(table.unpack, {}, 1, m) then i = m else j = m end
    end
    local function foo (_, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _,
                        _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _, _,
                        ...)
    end
    local overflows = 0
    for delta = 30, 50 do
        for level = 2, 3 do
            xpcall(function () foo(table.unpack({}, 1, i - delta)) end,
                   function (message)
                       if string.find(message, "stack overflow", 1, true) then
                           overflows = overflows + 1
                       end
                       return debug.getlocal(level, -10000)
                   end)
        end
    end
    return "survived", math.type(i), overflows > 0
LUA);

echo json_encode($result), "\n";
?>
--EXPECT--
["survived","integer",true]
