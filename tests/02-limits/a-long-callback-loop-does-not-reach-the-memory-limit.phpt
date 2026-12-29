--TEST--
A loop of callbacks whose Lua function catches errors, makes proxies or finalised tables does not reach the memory limit
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Each callback below returns before the next one starts, so the script's own
// garbage (errors it caught, proxies, tables with finalisers) is released as the
// loop goes. A ledger of 2 MiB cannot hold what one row makes: a loop that releases
// nothing until the call returns would be refused. Each row runs about half as many
// rounds again as it needs for that. The coroutines row only shows that a loop of
// coroutines stays within the budget: it passes without the clean-up as well.

final class Thing
{
	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}
}

$scripts = [
	'tables with a finaliser' => [3500, 'local mt = {__gc = function() end} local f = function() for i = 1, 20 do setmetatable({}, mt) end end for i = 1, N do host.calls(f) end'],
	'proxies' => [35000, 'local f = function() local o = host.make() end for i = 1, N do host.calls(f) end'],
	'caught errors' => [35000, 'local f = function() pcall(host.fail) end for i = 1, N do host.calls(f) end'],
	'coroutines' => [5000, 'local f = function() local co = coroutine.wrap(function() coroutine.yield() end) co() end for i = 1, N do host.calls(f) end'],
	'proxies called from a list' => [4500, 'local items = {1,2,3,4,5,6,7,8} local f = function(x) local o = host.make() return o:id() + x end for i = 1, N do host.each(items, f) end'],
];

foreach ($scripts as $name => [$rounds, $script]) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 60.0,
		wallClockSeconds: 90.0,
		memoryBytes: 2 * 1024 * 1024,
	)));
	$sandbox->registerClass(Thing::class);
	$sandbox->registerLibrary('host', [
		'calls' => static function (mixed $callback): void {
			(void) $callback();
		},
		'each' => static function (array $items, mixed $callback): void {
			foreach ($items as $item) {
				(void) $callback($item);
			}
		},
		'make' => static fn(): Thing => new Thing(),
		'fail' => static fn() => throw new RuntimeError('soft'),
	]);
	$sandbox->setGlobal('N', $rounds);

	try {
		(void) $sandbox->eval($script);
		$outcome = 'returned';
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	$later = $sandbox->eval('return 1');
	echo $name, ': ', $outcome, ', a later call gives ', json_encode($later), "\n";
}
?>
--EXPECT--
tables with a finaliser: returned, a later call gives [1]
proxies: returned, a later call gives [1]
caught errors: returned, a later call gives [1]
coroutines: returned, a later call gives [1]
proxies called from a list: returned, a later call gives [1]
