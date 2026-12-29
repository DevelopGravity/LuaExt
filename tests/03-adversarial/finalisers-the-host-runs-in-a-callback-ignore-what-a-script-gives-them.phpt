--TEST--
The finalisers the extension runs inside a host callback do nothing for a value that is not theirs, and a script finaliser that reaches a value they finalised is refused cleanly
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Which finalisers run inside a host callback is decided by the address of the C
// function a value's __gc names, never by what a script can rewrite. A script that
// takes them from the registry (debugMutate and debugIntrospect) can give them to
// tables of its own, so that the collector calls them on a value that is no
// userdata of the extension's, or call them by hand with anything, twice, and none
// may read what it was not given. A script finaliser that runs later and reaches a
// value they already finalised finds it refused, not freed.

final class Thing
{
	public int $value = 4;

	#[LuaMethod]
	public function id(): int
	{
		return $this->value;
	}
}

$notes = [];

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true, debugMutate: true, debugIntrospect: true),
	limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 60.0, memoryBytes: 16 * 1024 * 1024),
));
$sandbox->registerClass(Thing::class);
$sandbox->registerLibrary('host', [
	'times' => static function (int $count, mixed $callback): void {
		for ($round = 0; $round < $count; $round++) {
			(void) $callback();
		}
	},
	'make' => static fn(): Thing => new Thing(),
	'wrap' => static fn(): mixed => $sandbox->wrapCallable(static fn(): int => 1),
	'fail' => static fn() => throw new RuntimeError('soft'),
	'note' => static function (string $text) use (&$notes): void {
		$notes[] = $text;
	},
]);

// 1. Every finaliser of the registry as the finaliser of dropped tables, collected inside a
//    callback; then each called by hand with every kind of value, twice.
(void) $sandbox->eval(<<<'LUA'
	local live = host.make()
	local survivor = host.make()
	local failure = select(2, pcall(host.fail))
	local callable = host.wrap()
	local finalisers = {}

	for _, metatable in next, debug.getregistry() do
		if type(metatable) == "table" then
			local fn = rawget(metatable, "__gc")
			if type(fn) == "function" then finalisers[#finalisers + 1] = fn end
		end
	end

	host.note("finalisers found: " .. (#finalisers >= 3 and "at least the error value's, the callable's and the proxy's" or tostring(#finalisers)))

	host.times(1, function()
		for _, fn in ipairs(finalisers) do
			for i = 1, 5 do setmetatable({}, { __gc = fn }) end
		end
		collectgarbage() collectgarbage()
	end)

	local values = { 0, 1.5, "text", {}, print, live, failure, callable, io.stdout, coroutine.create(function() end), true }

	for _, fn in ipairs(finalisers) do
		pcall(fn)

		for _, value in ipairs(values) do
			pcall(fn, value)
			pcall(fn, value)
		end
	end

	host.note("a proxy the finalisers were never given still answers: " .. tostring(survivor:id()))
	host.note("one they were given by hand is refused: " .. tostring(select(2, pcall(live.id, live))))
	LUA);
echo implode("\n", $notes), "\n";
$notes = [];

// 2. A finaliser of the script that runs when the callback has returned, and reaches the
//    proxy and the error value the extension finalised inside it. They were marked after
//    the holder, so they come first; a value marked before it would be kept for it.
(void) $sandbox->eval(<<<'LUA'
	local reached = function(holder)
		local proxy_ok, proxy_message = pcall(function() return holder.proxy:id() end)
		host.note("proxy finalised before: " .. tostring(proxy_ok) .. " / " .. tostring(proxy_message))
		host.note("error value finalised before reads as: " .. tostring(holder.failure))
	end

	host.times(1, function()
		-- Marked BEFORE the values it reaches (they are assigned afterwards), so that the
		-- values are called first: a finaliser that waits behind them is the only kind
		-- that can see them finalised.
		local holder = setmetatable({}, { __gc = reached })
		holder.proxy, holder.failure = host.make(), select(2, pcall(host.fail))
		holder = nil
		collectgarbage() collectgarbage()
		host.note("the script finaliser waited inside the callback")
	end)

	collectgarbage() collectgarbage()
	LUA);
echo implode("\n", $notes), "\n";
$notes = [];

// 3. The same with a callable: a fatal that the script cannot catch, as when a callable is
//    released by hand while it runs.
try {
	(void) $sandbox->eval(<<<'LUA'
		local reached = function(holder)
			holder.callable()
		end

		host.times(1, function()
			local holder = setmetatable({}, { __gc = reached })
			holder.callable = host.wrap()
			holder = nil
			collectgarbage() collectgarbage()
		end)

		collectgarbage() collectgarbage()
		LUA);
	echo "the finaliser called a callable that was already finalised\n";
} catch (HostAbortError $error) {
	echo get_class($error), ': ', $error->getMessage(), "\n";
}

echo json_encode($sandbox->eval('return 1 + 1')), "\n";
$sandbox->close();
?>
--EXPECT--
finalisers found: at least the error value's, the callable's and the proxy's
a proxy the finalisers were never given still answers: 4
one they were given by hand is refused: method 'id' must be called with a colon (obj:id(...))
the script finaliser waited inside the callback
proxy finalised before: false / method 'id' must be called with a colon (obj:id(...))
error value finalised before reads as: luaext error
DevelopGravity\LuaExt\Exception\HostAbortError: A host callback was invoked after its storage was released
[2]
