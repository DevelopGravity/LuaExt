--TEST--
A proxy whose metatable lost its finaliser leaves a valid payload that close() releases once
--EXTENSIONS--
luaext
--INI--
memory_limit=512M
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Secret
{
	public static int $destructed = 0;
	public static int $made = 0;

	public function __construct()
	{
		self::$made++;
	}

	#[LuaMethod]
	public function id(): int { return 1; }

	#[LuaMethod]
	public static function make(): Secret { return new Secret(); }

	public function __destruct()
	{
		self::$destructed++;
	}
}

function fresh(?Limits $limits = null): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true),
		limits: $limits ?? new Limits(cpuSeconds: 60.0, wallClockSeconds: 60.0),
	));
	$sandbox->registerClass(Secret::class);
	Secret::$destructed = 0;
	Secret::$made = 0;

	return $sandbox;
}

// The churn that used to free a payload the sandbox's list still pointed at.
$churn = <<<'LUA'
	local junk = {}
	for i = 1, 2000 do junk[i] = string.rep(string.char(0x41), 31 - (i % 8)) .. i end
	return "freed with no finaliser"
LUA;

// 1. __gc removed outright: the box is freed by Lua, the payload is not.
$sandbox = fresh();
$sandbox->setGlobal('s', new Secret());
echo $sandbox->eval('debug.getmetatable(s).__gc = nil keep = Secret.make() s = nil '
	. 'collectgarbage() collectgarbage() ' . $churn)[0], "\n";
echo "live=", $sandbox->stats()->liveObjectProxies, "\n";
gc_collect_cycles();
echo "survived gc_collect_cycles\n";
$sandbox->close();
echo "destructed=", Secret::$destructed, " of ", Secret::$made, "\n";

// 2. __gc replaced by a resurrecting finaliser.
$sandbox = fresh();
$sandbox->setGlobal('s', new Secret());
(void) $sandbox->eval('debug.getmetatable(s).__gc = function(u) kept = u end s = nil '
	. 'collectgarbage() collectgarbage()');
gc_collect_cycles();
echo "resurrected, kept: ", $sandbox->eval('return type(kept)')[0], "\n";
gc_collect_cycles();
$sandbox->close();
echo "destructed=", Secret::$destructed, "\n";

// 3. The original finaliser called by hand, twice, on one proxy.
$sandbox = fresh();
$sandbox->setGlobal('s', new Secret());
echo $sandbox->eval(<<<'LUA'
	local finaliser = debug.getmetatable(s).__gc
	finaliser(s)
	finaliser(s)
	return "called twice"
LUA)[0], "\n";
echo "live=", $sandbox->stats()->liveObjectProxies, "\n";
$sandbox->close();
echo "destructed=", Secret::$destructed, "\n";

// 4. A proxy whose box is called by hand then used: refused, not read.
$sandbox = fresh();
$sandbox->setGlobal('s', new Secret());
echo $sandbox->eval(<<<'LUA'
	debug.getmetatable(s).__gc(s)
	local ok, message = pcall(function() return s:id() end)
	return tostring(ok)
LUA)[0], "\n";
$sandbox->close();
echo "destructed=", Secret::$destructed, "\n";

// 5. Proxies made and dropped with no finaliser fill the budget, and the
// refusal is the catchable memory error, not a PHP fatal.
$sandbox = fresh(new Limits(memoryBytes: 8 * 1024 * 1024, cpuSeconds: 60.0, wallClockSeconds: 60.0));
try {
	(void) $sandbox->eval(<<<'LUA'
		debug.getmetatable(Secret.make()).__gc = nil
		for i = 1, 1000000 do
			local dropped = Secret.make()
		end
		return "never reached"
	LUA);
	echo "no limit hit\n";
} catch (MemoryLimitError $error) {
	echo "MemoryLimitError\n";
}
$sandbox->close();
echo "all destructed: ", Secret::$destructed === Secret::$made ? "yes" : "no", "\n";

?>
--EXPECT--
freed with no finaliser
live=2
survived gc_collect_cycles
destructed=2 of 2
resurrected, kept: userdata
destructed=1
called twice
live=0
destructed=1
false
destructed=1
MemoryLimitError
all destructed: yes
