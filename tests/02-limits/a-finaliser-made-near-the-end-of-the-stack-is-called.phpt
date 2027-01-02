--TEST--
Every finaliser made on a small stack runs in the end, and every host object a script drops is released before close()
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (!class_exists(Fiber::class)) {
	die('skip Fibers are not available');
}
?>
--INI--
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Tracked
{
	public static int $made = 0;
	public static int $gone = 0;

	#[LuaMethod('new')]
	public function __construct()
	{
		self::$made++;
	}

	#[LuaMethod]
	public function value(): int
	{
		return 1;
	}

	public function __destruct()
	{
		self::$gone++;
	}
}

// A collection that finds the stack nearly used up leaves a finaliser queued; it must be
// called when the stack has unwound, however close to the line it was asked for.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(gcControl: true),
	limits: new Limits(memoryBytes: null, cpuSeconds: 30.0, wallClockSeconds: 60.0),
));
$sandbox->registerClass(Tracked::class, luaName: 'Tracked');

// How much stack a level needs differs from build to build (an unoptimised or a
// sanitized one needs several times more), so take the smallest stack on which a
// little recursion fits: the end of it is what this test has to come near.
foreach (range(128, 4096, 32) as $kibibytes) {
	ini_set('fiber.stack_size', $kibibytes . 'k');
	$probe = new Fiber(static fn(): array => $sandbox->eval(
		'local depth = 0 local function down() depth = depth + 1 pcall(down) end down() return depth',
	));

	try {
		$probe->start();

		if ($probe->getReturn()[0] >= 10) {
			break;
		}
	} catch (Throwable) {
		continue; // PHP itself does not run here, or not even the first call fits
	}
}

$fiber = new Fiber(static fn(): array => $sandbox->eval(<<<'LUA'
	local made, ran = 0, 0
	local function finaliser() made = made + 1 setmetatable({}, {__gc = function() ran = ran + 1 end}) collectgarbage() end
	local function host_object() local object = Tracked.new() object = nil collectgarbage() end
	local through = setmetatable({}, {__index = function(_, f) f() return 1 end})
	-- Steps of different frame sizes, so that the depth reached at the bottom varies.
	local steps = {
		function(f) pcall(f) end,
		function(f) string.gsub('x', 'x', f) end,
		function(f) return through[f] end,
		function(f) table.sort({2, 1}, function() f() return false end) end,
		function(f) string.format('%s', setmetatable({}, {__tostring = function() f() return '' end})) end,
	}
	local function down(mix, level)
		pcall(finaliser)
		pcall(host_object)
		steps[(mix // 5 ^ (level % 5) // 1 | 0) % 5 + 1](function() down(mix, level + 1) end)
	end
	for mix = 0, 1500 do pcall(down, mix, 0) end
	collectgarbage() collectgarbage()
	return made, ran
	LUA));
$fiber->start();
[$made, $ran] = $fiber->getReturn();

echo $made > 1000 ? 'many finalisers made' : "too few: $made", "\n";
echo $ran === $made ? 'every finaliser ran' : "finalisers lost: " . ($made - $ran), "\n";

(void) $sandbox->eval('collectgarbage() collectgarbage()');
echo Tracked::$made > 100 && Tracked::$gone === Tracked::$made ? 'every host object released before close' : 'host objects held: ' . (Tracked::$made - Tracked::$gone), "\n";

$sandbox->close();
?>
--EXPECT--
many finalisers made
every finaliser ran
every host object released before close
