--TEST--
A registry entry the extension relies on, deleted or replaced under debugMutate, leaves host calls refused or working as before
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Held
{
	public static int $destructed = 0;

	#[LuaMethod]
	public function id(): int { return 1; }

	#[LuaMethod]
	public static function make(): Held { return new Held(); }

	public function __destruct()
	{
		self::$destructed++;
	}
}

function fresh(): Sandbox
{
	$filesystem = new MemoryFileSystem();
	$filesystem->files['/f.txt'] = 'contents';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, vfs: true),
		filesystem: $filesystem,
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Held::class);
	$sandbox->setGlobal('s', new Held());
	$sandbox->registerLibrary('host', [
		'take' => static function (mixed $callable): void {},
		'fail' => static function (): never { throw new RuntimeError('catchable'); },
	]);

	return $sandbox;
}

// Shared by the scripts: the metatable of `s`, its registry key, the userdata
// slot-0 owner of the refs table (once a function crossed), and a light
// userdata (a registry key).
$prelude = <<<'LUA'
	host.take(function() end)
	local registry = debug.getregistry()
	local proxy_metatable = debug.getmetatable(s)
	local owner, light
	for key, value in next, registry do
		if type(key) == "userdata" and not light then light = key end
		if type(value) == "table" then
			for inner_key, inner in next, value do
				if type(inner) == "userdata" and math.type(inner_key) == "integer" then
					local metatable = debug.getmetatable(inner)
					if metatable and metatable.__gc and metatable ~= proxy_metatable then owner = inner end
				end
			end
		end
	end
	local _, error_value = pcall(host.fail)
LUA;

$scripts = [
	// Delete the buffer box metatable so lauxlib builds a fresh one, then
	// hand its finalisers every kind of value, twice each, including a real
	// box the finaliser itself captured.
	'buffer box rebuilt' => <<<'LUA'
		local function long_buffer() return table.concat({string.rep("x", 100000), string.rep("y", 100000)}) end
		long_buffer()
		registry["_UBOX*"] = nil
		long_buffer()
		local rebuilt = registry["_UBOX*"]
		if not rebuilt then return "not rebuilt" end
		local finalise, close, captured = rebuilt.__gc, rebuilt.__close, nil
		rebuilt.__gc = function(box) captured = captured or box return finalise(box) end
		for i = 1, 5 do long_buffer() end
		collectgarbage() collectgarbage()
		local victims = { s, owner, error_value, light, captured }
		local count = 0
		for _, victim in ipairs(victims) do
			for round = 1, 2 do
				pcall(finalise, victim) pcall(close, victim)
				count = count + 1
			end
		end
		return (captured and "captured a box, " or "no box captured, ") .. count .. " calls"
LUA,
	// The proxy identity map deleted: every proxy refuses, none is followed.
	'proxy map deleted' => <<<'LUA'
		local map
		for key, value in next, registry do
			if type(key) == "userdata" and type(value) == "table" and value[proxy_metatable] ~= nil then map = key end
		end
		registry[map] = nil
		local ok = pcall(function() return s:id() end)
		collectgarbage() collectgarbage()
		return "refused " .. tostring(not ok)
LUA,
	// The map replaced by one that vouches for the error metatable too: size
	// and magic still have to agree before a payload is read.
	'proxy map replaced' => <<<'LUA'
		local map
		for key, value in next, registry do
			if type(key) == "userdata" and type(value) == "table" and value[proxy_metatable] ~= nil then map = key end
		end
		local forged = { [debug.getmetatable(error_value)] = light, [proxy_metatable] = light }
		registry[map] = forged
		debug.setmetatable(owner, proxy_metatable)
		debug.setmetatable(error_value, proxy_metatable)
		local ok = pcall(function() return owner:id() end)
		pcall(function() return error_value:id() end)
		collectgarbage() collectgarbage()
		return "refused " .. tostring(not ok)
LUA,
	// The error metatable deleted, then replaced by a table of the script's
	// choosing: values stop being recognised, nothing is followed.
	'error metatable swapped' => <<<'LUA'
		local error_metatable = debug.getmetatable(error_value)
		local key
		for k, value in next, registry do
			if value == error_metatable and type(k) == "userdata" then key = k end
		end
		registry[key] = nil
		pcall(host.fail)
		registry[key] = { __gc = function() end }
		pcall(host.fail)
		collectgarbage() collectgarbage()
		return "survived"
LUA,
	// The refs table deleted and then rebuilt by the next crossing.
	'refs table deleted' => <<<'LUA'
		local refs
		for key, value in next, registry do
			if type(key) == "userdata" and type(value) == "table" and value[0] == owner then refs = key end
		end
		registry[refs] = nil
		collectgarbage() collectgarbage()
		host.take(function() end)
		host.take(function() end)
		collectgarbage() collectgarbage()
		return "survived"
LUA,
	// Every anonymous userdata slot of the registry replaced and the class
	// metatable deleted, so the next proxy rebuilds it. Dispatch closures
	// capture a registration number, not a registry value, so the rebuilt
	// metatable works and nothing the script wrote is followed.
	'class metatable rebuilt' => <<<'LUA'
		local key
		for k, value in next, registry do
			if value == proxy_metatable and type(k) == "userdata" then key = k end
		end
		for k, value in next, registry do
			if math.type(k) == "integer" and k > 0 and type(value) == "userdata"
				and debug.getmetatable(value) == nil then
				registry[k] = {}
			end
		end
		registry[key] = nil
		local ok, message = pcall(function()
			local fresh = Held.make()
			return fresh:id()
		end)
		collectgarbage() collectgarbage()
		return "refused " .. tostring(not ok)
LUA,
];

foreach ($scripts as $name => $body) {
	$sandbox = fresh();
	try {
		echo $name, ": ", $sandbox->eval($prelude . "\n" . $body)[0], "\n";
	} catch (RuntimeError $error) {
		echo $name, ": refused with an error\n";
	}
	gc_collect_cycles();
	$sandbox->close();
}

echo "survived\n";

?>
--EXPECT--
buffer box rebuilt: captured a box, 10 calls
proxy map deleted: refused true
proxy map replaced: refused true
error metatable swapped: survived
refs table deleted: survived
class metatable rebuilt: refused false
survived
