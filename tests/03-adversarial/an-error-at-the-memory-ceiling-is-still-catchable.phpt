--TEST--
Turning a Lua error into an exception at the memory ceiling stays catchable and the request continues
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\LuaThrowable;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The script fills the heap to just under the ceiling, forces a full
// collection between the error's capture and its conversion, and raises
// through a nameless frame. Converting the trace must not allocate in Lua: at
// the ceiling an allocation outside a protected call would end the request.
$limit = 4 * 1024 * 1024;
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $limit)));

$lua = <<<'LUA'
local limit = ...
KEEP = table.create(200000)
local n = 0
for round = 1, 20 do
  while collectgarbage("count") * 1024 < limit - 100 * 1024 do n = n + 1 KEEP[n] = {n, n, n, n, n, n, n, n} end
end
local co = coroutine.create(function()
  local guard <close> = setmetatable({}, {__close = function() local s = ("y"):rep(4096) .. "z" end})
  coroutine.yield()
end)
coroutine.resume(co);
local bomb = setmetatable({}, {__tostring = function()
  for i = 1, 1000 do n = n + 1 KEEP[n] = {n, n, n, n, n, n, n, n} end
  return "boom"
end});
(function() return error end)()(bomb)
LUA;

try {
	$result = $sandbox->compile($lua, '=attack')->call($limit);
	echo 'returned: ', json_encode($result), "\n";
} catch (Throwable $error) {
	echo 'host caught ', $error instanceof LuaThrowable ? 'a LuaThrowable' : get_class($error), "\n";
}

echo "host continues\n";
?>
--EXPECT--
host caught a LuaThrowable
host continues
