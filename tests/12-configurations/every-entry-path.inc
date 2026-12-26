<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ClosedSandboxError;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * The class the scripts drive: every call into one of its methods crosses the
 * extension's entry gate on the way back into PHP.
 */
final class EveryPathCounter
{
	private int $total = 0;

	#[LuaMethod]
	public function __construct() {}

	#[LuaMethod]
	public function add(int $by): int
	{
		$this->total += $by;

		return $this->total;
	}
}

/**
 * Reaches every way a PHP caller can enter the gated Sandbox and LuaFunction
 * methods, printing one line per path. The expected output is identical in every
 * PHP configuration, so a configuration that breaks a path shows as a diff.
 */
function run_every_entry_path(): void
{
	printf("static: %s\n", Sandbox::luaVersion() !== '' ? 'yes' : 'no');

	$sandbox = new Sandbox();
	$sandbox->registerClass(EveryPathCounter::class, luaName: 'counter_class');
	$sandbox->registerLibrary('host', [
		'twice' => static fn (int $value): int => $value * 2,
		'each' => static fn (LuaFunction $callback): mixed => $callback->call(3)[0],
	]);

	printf("eval: %s\n", json_encode($sandbox->eval('return host.twice(21)')));

	$compiled = $sandbox->compile(
		'local counter = counter_class.new() '
		. 'for i = 1, 1000 do counter:add(1) end '
		. 'return counter:add(0)'
	);
	printf("compiled function: %s\n", json_encode($compiled->call()));

	printf("callback into Lua: %s\n", json_encode(
		$sandbox->eval('return host.each(function(x) return x + 1 end)')
	));

	$firstClass = $sandbox->eval(...);
	printf("first-class callable: %s\n", json_encode($firstClass('return 7')));

	$reflection = new ReflectionMethod($sandbox, 'eval');
	printf("reflection: %s\n", json_encode($reflection->invoke($sandbox, 'return 8')));

	$sum = 0;
	for ($call = 0; $call < 3000; $call++) {
		$sum += $sandbox->eval('return host.twice(1)')[0];
	}
	printf("repeated calls: %d\n", $sum);

	$sandbox->close();
	try {
		(void) $sandbox->eval('return 1');
		echo "closed sandbox: NOT REFUSED\n";
	} catch (ClosedSandboxError $error) {
		printf("closed sandbox: %s\n", (new ReflectionClass($error))->getShortName());
	}

	$limited = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 0.05, wallClockSeconds: 10.0),
	));
	try {
		(void) $limited->eval('while true do end');
		echo "limit: NOT ENFORCED\n";
	} catch (CpuLimitError | WallClockLimitError $error) {
		printf("limit: %s\n", (new ReflectionClass($error))->getShortName());
	}
}
