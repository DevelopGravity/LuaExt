--TEST--
A proxy box and the reference owner, both reachable under debugMutate, cannot be passed to each other's finaliser
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Secret
{
	public static int $destructed = 0;

	#[LuaMethod]
	public function id(): int { return 1; }

	public function __destruct()
	{
		self::$destructed++;
	}
}

function fresh(): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true),
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Secret::class);
	$sandbox->setGlobal('s', new Secret());
	$sandbox->registerLibrary('host', [
		'take' => static function (mixed $callable): void {},
		'fail' => static function (): never { throw new RuntimeError('catchable'); },
	]);

	return $sandbox;
}

// Finds the finalising userdata slot-0 owner of the refs table, which exists
// once a function has crossed to PHP, and runs one attack from `mode`.
$script = <<<'LUA'
	host.take(function() end)
	local owner
	for _, value in pairs(debug.getregistry()) do
		if type(value) == "table" then
			for key, inner in next, value do
				if type(inner) == "userdata" and math.type(key) == "integer" then
					local metatable = debug.getmetatable(inner)
					if metatable and metatable.__gc and metatable ~= debug.getmetatable(s) then
						owner = inner
					end
				end
			end
		end
	end
	if not owner then return "no owner found" end

	local proxy_metatable, owner_metatable = debug.getmetatable(s), debug.getmetatable(owner)
	if MODE == "owner finaliser on a proxy" then
		owner_metatable.__gc(s)
	elseif MODE == "proxy finaliser on the owner" then
		proxy_metatable.__gc(owner)
	elseif MODE == "proxy metatable stamped on the owner" then
		debug.setmetatable(owner, proxy_metatable)
		proxy_metatable.__gc(owner)
	elseif MODE == "owner metatable stamped on a proxy" then
		debug.setmetatable(s, owner_metatable)
	end
	collectgarbage() collectgarbage()
	return "survived"
LUA;

foreach ([
	'owner finaliser on a proxy',
	'proxy finaliser on the owner',
	'proxy metatable stamped on the owner',
	'owner metatable stamped on a proxy',
] as $mode) {
	$sandbox = fresh();
	$sandbox->setGlobal('MODE', $mode);
	echo $mode, ": ", $sandbox->eval($script)[0], "\n";
	$sandbox->close();
}

// Lua's own buffer box finaliser, and a light userdata handed to a metamethod
// that reads a full one: neither may follow a pointer that is not theirs.
$sandbox = fresh();
$sandbox->setGlobal('MODE', 'buffers');
echo "buffer box: ", $sandbox->eval(<<<'LUA'
	local big = table.concat({string.rep("x", 100000), string.rep("y", 100000)})
	local buffer_metatable = debug.getregistry()["_UBOX*"]
	if not buffer_metatable then return "no buffer metatable" end
	local _, error_value = pcall(host.fail)
	buffer_metatable.__gc(error_value)
	buffer_metatable.__gc(s)
	buffer_metatable.__close(s)
	debug.setmetatable(error_value, buffer_metatable)
	debug.setmetatable(s, buffer_metatable)
	s = nil
	collectgarbage() collectgarbage()
	return "survived"
LUA)[0], "\n";
$sandbox->close();

echo "light userdata: ", fresh()->eval(<<<'LUA'
	local light
	for key in pairs(debug.getregistry()) do
		if type(key) == "userdata" then light = key break end
	end
	local error_metatable
	for _, value in pairs(debug.getregistry()) do
		if type(value) == "table" and rawget(value, "__tostring") and rawget(value, "__metatable") == false
			and rawget(value, "__gc") and not rawget(value, "__index") then
			error_metatable = value
		end
	end
	if not light or not error_metatable then return "nothing to stamp" end
	debug.setmetatable(light, error_metatable)
	return type(tostring(light))
LUA)[0], "\n";

echo "destructed all: ", Secret::$destructed > 0 ? "yes" : "no", "\n";

?>
--EXPECT--
owner finaliser on a proxy: survived
proxy finaliser on the owner: survived
proxy metatable stamped on the owner: survived
owner metatable stamped on a proxy: survived
buffer box: survived
light userdata: string
destructed all: yes
