--TEST--
debug.setlocal refuses a C frame's slots, on the running stack and on another thread's, so a build in progress keeps its shell
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A class constant that autoloads on the first instantiation puts host PHP
// between .new's shell being pushed and bound. The autoloader re-enters the
// sandbox on the same Lua stack, where .new is a C frame at level 2 whose
// slot 1 holds the shell. setlocal(level, slot, nil) used to clear that slot,
// and a collection (the class's __gc is stripped, so nothing else holds the
// shell) freed it before bind() wrote into it.
final class Late
{
	public int $x = MissingOne::X;

	#[LuaMethod]
	public function __construct() {}

	#[LuaMethod]
	public function id(): int { return 7; }
}

final class LateThread
{
	public int $x = MissingTwo::X;

	#[LuaMethod]
	public function __construct() {}

	#[LuaMethod]
	public function id(): int { return 8; }
}

$sandbox = null;
$attempts = [];

// The first load of each constant refuses, which interns the class metatable
// before the build that matters; the second runs the attack.
spl_autoload_register(static function (string $class) use (&$sandbox, &$attempts): void {
	if ($class !== 'MissingOne' && $class !== 'MissingTwo') {
		return;
	}

	$attempts[$class] = ($attempts[$class] ?? 0) + 1;

	if ($attempts[$class] === 1) {
		throw new RuntimeException('not yet');
	}

	$attack = $class === 'MissingOne' ? 'attack_main' : 'attack_thread';
	echo $class, ": ", $sandbox->eval("return $attack()")[0], "\n";
	eval("final class $class { const X = 5; }");
});

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(debugMutate: true, debugIntrospect: true),
	limits: new Limits(cpuSeconds: 20.0),
));
$sandbox->registerClass(Late::class);
$sandbox->registerClass(LateThread::class);

foreach (['Late', 'LateThread'] as $name) {
	try {
		(void) $sandbox->eval("return $name.new()");
	} catch (Throwable $error) {
		echo $name, " first: ", $error->getMessage(), "\n";
	}
}

echo ($sandbox->eval(<<<'LUA'
	-- Take the finaliser from every proxy metatable: only the shell's stack
	-- slot keeps a shell alive now.
	for _, value in pairs(debug.getregistry()) do
		if type(value) == "table" and rawget(value, "__gc") and type(rawget(value, "__index")) == "table"
			and rawget(value, "__index").id then
			value.__gc = nil
		end
	end

	local function sweep(thread)
		local cleared, refused = 0, 0
		local level = 0
		while true do
			local info
			if thread then info = debug.getinfo(thread, level, "S") else info = debug.getinfo(level, "S") end
			if not info then break end
			if info.what == "C" then
				for slot = 1, 3 do
					local name
					if thread then name = debug.setlocal(thread, level, slot, nil)
					else name = debug.setlocal(level, slot, nil) end
					if name == nil then refused = refused + 1 else cleared = cleared + 1 end
				end
			end
			level = level + 1
		end
		for i = 1, 4 do collectgarbage() end
		junk = {}
		for i = 1, 3000 do junk[i] = string.rep("A", 8 + i % 24) .. i end
		return "cleared=" .. cleared .. " refused=" .. tostring(refused > 0)
	end

	local thread
	function attack_main() return sweep(nil) end
	function attack_thread() return sweep(thread) end

	local ok, made = pcall(function() local built = Late.new() return built:id() end)
	local main_built = ok and made
	thread = coroutine.create(function() local built = LateThread.new() return built:id() end)
	local resumed, value = coroutine.resume(thread)
	return tostring(main_built) .. "/" .. tostring(resumed and value)
LUA)[0]), "\n";

$sandbox->close();
echo "closed\n";

?>
--EXPECT--
Late first: not yet
LateThread first: not yet
MissingOne: cleared=0 refused=true
MissingTwo: cleared=0 refused=true
7/8
closed
