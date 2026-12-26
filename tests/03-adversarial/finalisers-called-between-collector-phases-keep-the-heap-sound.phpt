--TEST--
Queued finalisers run only between collector cycles, so what they keep alive is still sound afterwards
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
 * Callbacks return results large enough that the collector steps inside their
 * pushes, in every phase, and the finalisers refused there are run when a
 * callback returns. Several hundred objects have finalisers that resurrect
 * them into a graveyard and a later pass reads every one of them back, along
 * with the tables each refers to. One finaliser asks for more than is left under
 * the memory limit, so that collections also start from inside the queue.
 *
 * This checks that the heap stays sound. It is not proof of the rule that the
 * queue never runs during a sweep: it passes without that rule too.
 */
$script = <<<'LUA'
	local graveyard = {}
	local created = 0
	local finalised = 0

	local function make(index)
		local payload = {}
		for slot = 1, 4 do payload[slot] = {index, slot, string.rep('p', 20 + slot)} end
		local object = {index = index, payload = payload, text = 'object-' .. index}
		setmetatable(object, {__gc = function(dead)
			finalised = finalised + 1
			graveyard[dead.index % 300 + 1] = dead
			-- Keeps allocating while it runs, which steps the collector.
			local scratch = {}
			for slot = 1, 20 do scratch[slot] = {dead.index, string.rep('s', 16)} end
			if dead.index == 5000 then
				-- Asks for more than the garbage left leaves free, which makes the
				-- allocator collect in an emergency before it can answer.
				local big = string.rep('x', 5 * 1024 * 1024)
				if #big ~= 5 * 1024 * 1024 then error('short') end
			end
		end})
		created = created + 1
		return object
	end

	local rounds = 400
	for round = 1, rounds do
		-- A burst of finalisable garbage per round, so each cycle queues a long list.
		for burst = 1, 25 do make((round - 1) * 25 + burst) end
		-- Uses what finalisers kept earlier, while the collector is mid-cycle.
		for position = 1, 300, 37 do
			local kept = graveyard[position]
			if kept ~= nil and (kept.payload[2][1] ~= kept.index or kept.text ~= 'object-' .. kept.index) then
				error('a kept object was damaged')
			end
		end
		local reply = host.big(round + 1)
		if #reply ~= 149 then error('a callback result arrived damaged: ' .. #reply) end
	end

	-- Walks the collector one small step at a time with a callback return after each,
	-- so returns land in the mark, the atomic and every sweep phase of the cycles
	-- that queue a fresh burst of finalisers.
	for step = 1, 4000 do
		if step % 40 == 0 then
			for burst = 1, 60 do make(rounds * 25 + step * 60 + burst) end
		end
		collectgarbage('step', 0)
		local reply = host.big(step % 7 == 0 and -1 or 1)
		if #reply < 1 then error('a callback result arrived damaged') end
	end

	collectgarbage()
	collectgarbage()

	-- Read back everything the finalisers kept alive.
	local checked, damaged = 0, 0
	for position = 1, 300 do
		local object = graveyard[position]
		local sum = 0
		for slot = 1, 4 do
			local entry = object.payload[slot]
			if entry[1] ~= object.index or entry[2] ~= slot or entry[3] ~= string.rep('p', 20 + slot) then
				damaged = damaged + 1
			end
			sum = sum + entry[2]
		end
		if sum ~= 10 or object.text ~= 'object-' .. object.index then damaged = damaged + 1 end
		checked = checked + 1
	end
	return created, finalised > 300, checked == 300, damaged
LUA;

foreach (['incremental', 'generational'] as $mode) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: Capabilities::untrusted()->with(gcControl: true),
		limits: new Limits(cpuSeconds: 120.0, wallClockSeconds: 120.0, memoryBytes: 8 * 1024 * 1024),
	));
	$sandbox->registerLibrary('host', [
		'big' => static fn (int $round): array => array_map(
			static fn (int $slot): array => [$round, $slot, str_repeat('b', 8)],
			range(1, $round < 0 ? 3000 : ($round > 1 ? 150 : 2)),
		),
	]);

	(void) $sandbox->eval("collectgarbage('$mode')");

	try {
		[$created, $ran, $complete, $damaged] = $sandbox->eval($script);
		printf("%s: created %d, finalisers ran %s, all kept objects read back %s, damaged %d\n",
			$mode, $created, var_export($ran, true), var_export($complete, true), $damaged);
	} catch (Throwable $error) {
		printf("%s: %s %s\n", $mode, (new ReflectionClass($error))->getShortName(), $error->getMessage());
	}

	$sandbox->close();
}
?>
--EXPECT--
incremental: created 16000, finalisers ran true, all kept objects read back true, damaged 0
generational: created 16000, finalisers ran true, all kept objects read back true, damaged 0
