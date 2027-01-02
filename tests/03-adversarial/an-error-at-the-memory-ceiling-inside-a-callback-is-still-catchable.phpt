--TEST--
Turning a Lua error into an exception at the memory ceiling inside a host callback reaches the host intact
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

$limit = 4 * 1024 * 1024;
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $limit)));

// The same body as the top-level test, run by a LuaFunction that a host
// callback calls, so an open protected call exists for a stray raise to land in.
$body = <<<'LUA'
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

$inner = $sandbox->compile($body, '=inner');

$sandbox->registerLibrary('host', [
	'run' => function () use ($inner, $limit): string {
		try {
			(void) $inner->call($limit);
			return 'returned';
		} finally {
			echo "callback finally\n";
		}
	},
]);

try {
	(void) $sandbox->eval('return host.run()', '=outer');
	echo "returned\n";
} catch (Throwable $error) {
	echo 'host caught ', $error instanceof LuaThrowable ? 'a LuaThrowable' : get_class($error), "\n";
}

$fresh = new Sandbox();
echo json_encode($fresh->eval('return 1')), "\n";
echo "host continues\n";
?>
--EXPECT--
callback finally
host caught a LuaThrowable
[1]
host continues
