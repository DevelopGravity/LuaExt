--TEST--
Finalisers that run when a host callback returns obey the same rules as any other: limits, fatals, nested entries
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A script's finaliser that was refused while a host callback was running is run
// when the callback returns, where no other host frame is open. It is script code
// there like anywhere: the limits stop it, a fatal in it ends the call, and a
// nested entry the host makes from the callback never runs it.

final class Obj
{
	public static Sandbox $sandbox;

	public int $value = 5;

	#[LuaMethod]
	public function collect(): int
	{
		(void) self::$sandbox->eval('collectgarbage()');

		return $this->value;
	}

	#[LuaMethod]
	public function other(): Obj
	{
		(void) self::$sandbox->eval('collectgarbage()');

		return new Obj();
	}

	#[LuaMethod]
	public static function fresh(): Obj
	{
		return new Obj();
	}

	#[LuaMethod]
	public function id(): int
	{
		return $this->value;
	}
}

$ran = [];

$build = static function (float $cpuSeconds) use (&$ran): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, gcControl: true),
		limits: new Limits(cpuSeconds: $cpuSeconds, wallClockSeconds: 30.0, memoryBytes: 8 << 20),
	));
	Obj::$sandbox = $sandbox;
	$sandbox->registerClass(Obj::class);
	$sandbox->registerLibrary('host', [
		'collect' => static function () use ($sandbox): array {
			(void) $sandbox->eval('collectgarbage()');

			return [1, 2, 3];
		},
		'nested' => static function () use ($sandbox, &$ran): void {
			(void) $sandbox->eval('collectgarbage()');
			$ran[] = 'nested entry ended';
		},
		'ran' => static function (string $marker) use (&$ran): void {
			$ran[] = $marker;
		},
	]);
	$sandbox->setGlobal('wrapped', $sandbox->wrapCallable(static function () use ($sandbox): string {
		(void) $sandbox->eval('collectgarbage()');

		return 'w';
	}));

	return $sandbox;
};

$cases = [
	'method, receiver finalised by hand' => ['5.0', 'local p = Obj.fresh() local gc = debug.getmetatable(p).__gc
		setmetatable({}, {__gc = function() host.ran("fin") gc(p) end})
		local v = p:collect() host.ran("returned " .. tostring(v)) local ok = pcall(p.id, p) return ok'],
	'method returning a proxy' => ['5.0', 'local p = Obj.fresh() local gc = debug.getmetatable(p).__gc
		setmetatable({}, {__gc = function() host.ran("fin") gc(p) end})
		local q = p:other() host.ran("returned " .. type(q)) return q:id()'],
	'callable box finalised by hand' => ['5.0', 'local f = wrapped
		setmetatable({}, {__gc = function() host.ran("fin") for i = 1, 5 do local n, v = debug.getupvalue(f, i) if type(v) == "userdata" then local m = debug.getmetatable(v) if m and m.__gc then m.__gc(v) end end end end})
		local v = f() host.ran("returned " .. tostring(v)) return (pcall(f))'],
	'library function, finaliser raises a fatal' => ['5.0', 'setmetatable({}, {__gc = function() host.ran("fin") string.dump(function() end) end})
		local ok = pcall(host.collect) host.ran("script went on") return ok'],
	'library function, finaliser loops' => ['0.3', 'setmetatable({}, {__gc = function() host.ran("fin") while true do end end})
		local ok = pcall(host.collect) host.ran("script went on") return ok'],
	'finaliser calls the same host function' => ['5.0', 'local n = 0 local mt = {}
		mt.__gc = function() n = n + 1 host.ran("fin") if n < 3 then setmetatable({}, mt) host.collect() end end
		setmetatable({}, mt)
		local t = host.collect() host.ran("returned") return n >= 1'],
	'a nested entry made by the callback' => ['5.0', 'setmetatable({}, {__gc = function() host.ran("fin") end})
		host.nested() host.ran("returned") return 1'],
];

foreach ($cases as $name => [$cpuSeconds, $script]) {
	$ran = [];
	$sandbox = $build((float) $cpuSeconds);

	try {
		$result = $sandbox->eval($script);
		$outcome = 'returned ' . json_encode($result);
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	printf("%-44s %s | ran=[%s]\n", $name, $outcome, implode(', ', array_unique($ran)));
}
?>
--EXPECT--
method, receiver finalised by hand           returned [false] | ran=[fin, returned 5]
method returning a proxy                     returned [5] | ran=[fin, returned userdata]
callable box finalised by hand               returned [true] | ran=[fin, returned w]
library function, finaliser raises a fatal   FeatureNotGrantedError | ran=[fin]
library function, finaliser loops            CpuLimitError | ran=[fin]
finaliser calls the same host function       returned [true] | ran=[fin, returned]
a nested entry made by the callback          returned [1] | ran=[nested entry ended, fin, returned]
