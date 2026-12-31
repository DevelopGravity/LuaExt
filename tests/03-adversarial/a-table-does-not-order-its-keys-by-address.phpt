--TEST--
A table does not order its object keys by their address, and tables with object keys still work
--EXTENSIONS--
luaext
--INI--
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Part 1. Where a table puts a function or a table used as a key is a fact a script can
// read back with 'next': for one table size it is the residue of a number modulo the
// size, and the residues for coprime sizes combine into that number. If the number is the
// low half of the address, two functions of the library are always the same distance
// apart, whichever process they are read in, and consecutive allocations come out in
// order. With a secret of the process mixed in, neither holds.
const POSITIONS = <<<'LUA'
	local function residue(key, bits)
		local modulus = (1 << bits) - 1
		local low, high = 0, modulus - 1
		while low < high do
			local middle = (low + high) // 2
			local candidate = table.create(0, 1 << bits)
			candidate[key] = true
			candidate[middle + modulus] = true  -- sits at node 'middle'
			if next(candidate) == key then high = middle else low = middle + 1 end
		end
		return low
	end

	-- The number the residues for four sizes combine into.
	local function position(key)
		local combined, step = 0, 1
		for _, bits in ipairs({13, 16, 17, 19}) do
			local modulus = (1 << bits) - 1
			local wanted = residue(key, bits)
			while combined % modulus ~= wanted do combined = combined + step end
			step = step * modulus
		end
		return combined
	end

	return {print = position(print), pcall = position(pcall), rep = position(string.rep)}
	LUA;

/** The positions of three of the library's functions, read in a fresh process. */
function positions_in_a_fresh_process(): array
{
	$script = tempnam(sys_get_temp_dir(), 'luaext-positions-') . '.php';
	file_put_contents($script, "<?php\nuse DevelopGravity\\LuaExt\\Limits;\nuse DevelopGravity\\LuaExt\\Sandbox;\n"
		. "use DevelopGravity\\LuaExt\\SandboxConfig;\n"
		. '$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 60.0, wallClockSeconds: 100.0)));' . "\n"
		. 'echo json_encode($sandbox->eval(' . var_export(POSITIONS, true) . ')[0]);' . "\n");

	$output = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d max_execution_time=100 -d extension_dir='
		. escapeshellarg(ini_get('extension_dir')) . ' -d extension=luaext ' . escapeshellarg($script) . ' 2>&1');
	unlink($script);

	return json_decode((string) $output, true) ?? ['unreadable' => $output];
}

$limits = new Limits(cpuSeconds: 60.0, wallClockSeconds: 100.0);
$sandbox = new Sandbox(new SandboxConfig(limits: $limits));
$here = $sandbox->eval(POSITIONS)[0];
$there = positions_in_a_fresh_process();

$distance = static fn(array $positions, string $function): int => ($positions[$function] - $positions['print']) & 0xffffffff;
echo json_encode([
	'pcall' => $distance($here, 'pcall') !== $distance($there, 'pcall'),
	'rep' => $distance($here, 'rep') !== $distance($there, 'rep'),
]), "\n";

// Tables created one after another are not walked in the order they were created.
[$ascending, $steps] = $sandbox->eval(<<<'LUA'
	local walked = table.create(0, 100000)
	for i = 1, 256 do walked[{}] = i end
	local previous, ascending, steps = nil, 0, 0
	for _, i in next, walked do
		if previous then
			steps = steps + 1
			if i > previous then ascending = ascending + 1 end
		end
		previous = i
	end
	return ascending, steps
	LUA);
echo $steps, ' ', $ascending > $steps / 4 && $ascending < $steps * 3 / 4 ? 'not in creation order' : "in order: $ascending", "\n";

// Part 2. Tables keyed by objects keep every behaviour they had.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(gcControl: true),
	limits: new Limits(memoryBytes: null, cpuSeconds: 60.0, wallClockSeconds: 100.0),
));

final class Counter
{
	public function value(): int
	{
		return 7;
	}
}

$sandbox->registerObject('counter', new Counter(), ['value']);
$sandbox->registerLibrary('host', ['noop' => static fn(): null => null]);
$sandbox->setGlobal('handle', $sandbox->wrapCallable(static fn(): int => 1));

$results = $sandbox->eval(<<<'LUA'
	local report = {}

	-- Insert, look up, overwrite, remove.
	local keys = {}
	local t = {}
	for i = 1, 200 do keys[i] = {} t[keys[i]] = i end
	local ok = true
	for i = 1, 200 do ok = ok and t[keys[i]] == i end
	for i = 1, 200, 2 do t[keys[i]] = -i end
	for i = 1, 200 do ok = ok and t[keys[i]] == (i % 2 == 1 and -i or i) end
	for i = 1, 200, 2 do t[keys[i]] = nil end
	local left = 0
	for _ in pairs(t) do left = left + 1 end
	report.basic = ok and left == 100 and t[{}] == nil

	-- Removing entries during a traversal.
	local walked, removed = 0, 0
	for key in next, t do
		walked = walked + 1
		t[key] = nil
		removed = removed + 1
	end
	report.removal_while_walking = walked == 100 and removed == 100 and next(t) == nil

	-- Growth through several rehashes.
	local grown = {}
	local grown_keys = {}
	for i = 1, 5000 do
		local key = i % 3 == 0 and function() return i end or {}
		grown_keys[i] = key
		grown[key] = i
	end
	local intact = true
	for i = 1, 5000 do intact = intact and grown[grown_keys[i]] == i end
	report.growth = intact

	-- Many keys, and every one walked exactly once.
	local many = {}
	local many_keys = {}
	for i = 1, 50000 do
		local key = {}
		many_keys[i] = key
		many[key] = i
	end
	local sum, count = 0, 0
	for _, value in pairs(many) do sum = sum + value count = count + 1 end
	local found = true
	for i = 1, 50000, 7 do found = found and many[many_keys[i]] == i end
	report.many = found and count == 50000 and sum == 50000 * 50001 // 2

	-- Light C functions and Lua functions as keys.
	local functions = {}
	functions[print] = "print"
	functions[string.rep] = "rep"
	functions[pcall] = "pcall"
	functions[host.noop] = "noop"
	report.functions = functions[print] == "print" and functions[string.rep] == "rep"
		and functions[pcall] == "pcall" and functions[host.noop] == "noop" and functions[tostring] == nil

	-- Proxies and handles of the host's own.
	local objects = {}
	objects[counter] = "counter"
	objects[handle] = "handle"
	report.host_objects = objects[counter] == "counter" and objects[handle] == "handle"
		and objects[print] == nil

	-- Weak keys and weak values.
	local weak_keys = setmetatable({}, {__mode = "k"})
	local weak_values = setmetatable({}, {__mode = "v"})
	local held = {}
	for i = 1, 300 do
		local key = {}
		weak_keys[key] = i
		weak_values[i] = {}
		if i % 3 == 0 then held[#held + 1] = key weak_values[i] = held[#held] end
	end
	collectgarbage() collectgarbage()
	local kept_keys, kept_values = 0, 0
	for _ in pairs(weak_keys) do kept_keys = kept_keys + 1 end
	for _ in pairs(weak_values) do kept_values = kept_values + 1 end
	report.weak = kept_keys == 100 and kept_values == 100

	return report
	LUA)[0];

ksort($results);
echo json_encode($results), "\n";
?>
--EXPECT--
{"pcall":true,"rep":true}
255 not in creation order
{"basic":true,"functions":true,"growth":true,"host_objects":true,"many":true,"removal_while_walking":true,"weak":true}
