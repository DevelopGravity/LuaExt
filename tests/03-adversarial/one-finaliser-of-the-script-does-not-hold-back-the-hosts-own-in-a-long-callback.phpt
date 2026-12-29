--TEST--
In one long host callback a waiting finaliser of the script holds back only the host values of its own batch, in both collector modes
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Inside a host callback that stays open, the script's own finalisers wait, and the
// extension's own (proxies, caught errors, callables) run as the collector reaches them.
// What a cycle queues is one batch; a finaliser of the script holds back what stands
// behind it in its own batch, because it may use those values, and nothing of a later
// batch. So one script table with a __gc, dropped in the first round, does not leave
// 100,000 later rounds to fill the memory limit.

final class Thing
{
	public static int $released = 0;

	#[LuaMethod]
	public function id(): int
	{
		return 7;
	}

	public function __destruct()
	{
		self::$released++;
	}
}

$build = static function (): Sandbox {
	Thing::$released = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: 60.0, wallClockSeconds: 100.0, memoryBytes: 2 * 1024 * 1024),
	));
	$sandbox->registerClass(Thing::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'make' => static fn(): Thing => new Thing(),
		'released' => static fn(): int => Thing::$released,
		'fail' => static fn() => throw new RuntimeError('failed'),
	]);

	return $sandbox;
};

foreach (['incremental', 'generational'] as $mode) {
	foreach (['proxy' => 'local thing = host.make()', 'error' => 'pcall(host.fail)'] as $kind => $drop) {
		$sandbox = $build();

		try {
			(void) $sandbox->eval(<<<LUA
				collectgarbage('$mode')
				local first = true
				host.times(100000, function()
					if first then
						first = false
						setmetatable({}, {__gc = function() end})
					end
					$drop
				end)
				LUA);
			echo "$mode, a dropped $kind each round: ended\n";
		} catch (MemoryLimitError) {
			echo "$mode, a dropped $kind each round: MemoryLimitError\n";
		}

		$sandbox->close();
	}
}

// The batch rule is sound only because what a waiting finaliser reaches is never queued in a
// later batch than the finaliser itself. The owner below holds a proxy that the script still
// held when the owner was queued and dropped afterwards; a collection that does not restart
// (a young one in generational mode) must not queue the proxy behind the owner and finalise it
// before the owner's __gc runs.
foreach (['incremental' => 'collectgarbage("collect")', 'generational' => 'collectgarbage("step", 0)'] as $mode => $collect) {
	$sandbox = $build();
	$result = $sandbox->eval(<<<LUA
		collectgarbage('$mode')
		local result = {}
		host.times(1, function()
			HELD = host.make()
			do
				local owner = setmetatable({proxy = HELD}, {__gc = function(o)
					local ok, value = pcall(o.proxy.id, o.proxy)
					result[#result + 1] = 'the owner finds its proxy: ' .. tostring(ok) .. ' ' .. tostring(value)
				end})
			end
			$collect
			HELD = nil
			for i = 1, 4 do
				$collect
				host.times(1, function() end)
			end
			result[#result + 1] = 'released while the callback is open: ' .. host.released()
		end)
		return result
		LUA);
	echo "$mode: ", implode('; ', $result[0]), "\n";
	$sandbox->close();
}
?>
--EXPECT--
incremental, a dropped proxy each round: ended
incremental, a dropped error each round: ended
generational, a dropped proxy each round: ended
generational, a dropped error each round: ended
incremental: released while the callback is open: 0; the owner finds its proxy: true 7
generational: released while the callback is open: 0; the owner finds its proxy: true 7
