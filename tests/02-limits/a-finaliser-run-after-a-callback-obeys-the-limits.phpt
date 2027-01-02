--TEST--
Finalisers refused during a callback's result run once it has returned, under the same rules as any finaliser
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * Every allocation in the script's loop comes from a callback's result, so a
 * finaliser can only run where the collector was refused it inside the push
 * and the call that follows gives it its window.
 */
function run(string $script, ?Capabilities $capabilities = null, float $cpuSeconds = 20.0): array
{
	$notes = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: $capabilities ?? Capabilities::untrusted(),
		limits: new Limits(
			cpuSeconds: $cpuSeconds,
			wallClockSeconds: 50.0,
			memoryBytes: 8 * 1024 * 1024,
		),
	));
	$sandbox->registerLibrary('h', [
		'list' => static fn (): array => range(1, 20),
		'note' => static function () use (&$notes): int {
			return ++$notes;
		},
	]);

	try {
		$outcome = var_export($sandbox->eval($script)[0], true);
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	// Usable afterwards, and its latch was not left set. A spent CPU budget is
	// not refunded, so a call that ended in CpuLimitError is only closed.
	$after = $outcome === 'CpuLimitError' ? 'closed' : $sandbox->eval('return 1 + 1')[0];
	$sandbox->close();

	return [$outcome, $notes, $after];
}

// 1. A finaliser that never ends is stopped by the CPU limit of the outer call.
[$outcome, , $after] = run(<<<'LUA'
	setmetatable({}, {__gc = function() while true do end end})
	for i = 1, 400000 do local list = h.list() end
	return 'finished'
LUA, null, 1.0);
printf("endless: %s, afterwards %s\n", $outcome, $after);

// 2. A finaliser that calls the host again works, and finalisers do not nest:
// each of the 40 runs once, however many host calls the others make.
[$outcome, $notes, $after] = run(<<<'LUA'
	fired = 0
	for i = 1, 40 do
		setmetatable({}, {__gc = function()
			fired = fired + 1
			h.note()
			local list = h.list()
		end})
	end
	for i = 1, 400000 do
		local list = h.list()
		if fired >= 40 then break end
	end
	return fired
LUA);
printf("calls the host: fired %s, host notes %d, afterwards %s\n", $outcome, $notes, $after);

// 3. A stopped collector keeps its meaning: nothing is finalised behind its back.
[$outcome, , $after] = run(<<<'LUA'
	fired = 0
	setmetatable({}, {__gc = function() fired = fired + 1 end})
	collectgarbage('stop')
	for i = 1, 100000 do local list = h.list() end
	return fired
LUA, Capabilities::untrusted()->with(gcControl: true));
printf("stopped: fired %s, afterwards %s\n", $outcome, $after);

// 4. An ordinary error in such a finaliser is discarded, as anywhere else.
[$outcome, , $after] = run(<<<'LUA'
	fired = 0
	setmetatable({}, {__gc = function() fired = fired + 1 error('ignored') end})
	for i = 1, 400000 do
		local list = h.list()
		if fired >= 1 then break end
	end
	return fired
LUA);
printf("erroring: fired %s, afterwards %s\n", $outcome, $after);
?>
--EXPECT--
endless: CpuLimitError, afterwards closed
calls the host: fired 40, host notes 40, afterwards 2
stopped: fired 0, afterwards 2
erroring: fired 1, afterwards 2
