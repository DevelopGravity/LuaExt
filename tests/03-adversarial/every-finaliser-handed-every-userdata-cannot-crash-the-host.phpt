--TEST--
Every finalising metatable, called by hand or stamped onto every userdata a script can reach, cannot crash the host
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
	public static function make(): Held { return new Held(); }

	#[LuaMethod]
	public function id(): int { return 1; }

	public function __destruct()
	{
		self::$destructed++;
	}
}

// Under debugMutate a script reaches the registry, so it can lift every
// finalising metatable out of it and either call the finaliser on any value
// or stamp the metatable onto any userdata. Whatever a finaliser is handed it
// must prove (size, then its own magic, then identity) before following a
// pointer. Values: a proxy, a catchable error, the reference owner, class
// anchors, an open file, and Lua's own buffer box. The matrix is the point: a
// new kind of userdata or finaliser joins it by being reachable from the
// registry or from these roots.
$script = <<<'LUA'
	local filesystem_file = io.open("/f.txt", "r")
	local big = table.concat({string.rep("x", 100000), string.rep("y", 100000)})
	host.take(function() end)
	local _, error_value = pcall(host.fail)
	local proxy = Held.make()
	local values, metatables, seen = { proxy, error_value, filesystem_file }, {}, {}

	local function walk(table_value, depth)
		if seen[table_value] or depth > 3 then return end
		seen[table_value] = true
		for key, value in next, table_value do
			if type(value) == "userdata" then values[#values + 1] = value end
			if type(value) == "table" then
				if rawget(value, "__gc") then metatables[#metatables + 1] = value end
				if value ~= _G then walk(value, depth + 1) end
			end
		end
	end
	walk(debug.getregistry(), 0)
	for _, value in ipairs(values) do
		local metatable = debug.getmetatable(value)
		if metatable and rawget(metatable, "__gc") then metatables[#metatables + 1] = metatable end
	end

	local attempts = 0
	if MODE == "stamp" then
		for _, metatable in ipairs(metatables) do
			for _, value in ipairs(values) do
				debug.setmetatable(value, metatable)
				attempts = attempts + 1
			end
		end
	elseif MODE == "strip" then
		for _, metatable in ipairs(metatables) do metatable.__gc = nil metatable.__close = nil end
		attempts = #metatables
	else
		for _, metatable in ipairs(metatables) do
			for _, value in ipairs(values) do
				pcall(metatable.__gc, value)
				pcall(metatable.__close, value)
				attempts = attempts + 1
			end
		end
	end

	values, proxy, error_value, filesystem_file = nil, nil, nil, nil
	collectgarbage() collectgarbage()
	return attempts > 5 and "enough pairs" or ("only " .. attempts)
LUA;

foreach (['hand', 'stamp', 'strip'] as $mode) {
	$filesystem = new MemoryFileSystem();
	$filesystem->files['/f.txt'] = 'contents';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, vfs: true),
		filesystem: $filesystem,
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Held::class);
	$sandbox->setGlobal('MODE', $mode);
	$sandbox->registerLibrary('host', [
		'take' => static function (mixed $callable): void {},
		'fail' => static function (): never { throw new RuntimeError('catchable'); },
	]);
	echo $mode, ": ", $sandbox->eval($script)[0], "\n";
	gc_collect_cycles();
	$sandbox->close();
	echo "closed\n";
}

echo "survived\n";

?>
--EXPECT--
hand: enough pairs
closed
stamp: enough pairs
closed
strip: enough pairs
closed
survived
