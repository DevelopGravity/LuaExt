--TEST--
A library registration that fails inside a callback during a fatal unwind cannot end that fatal
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The outer call is unwinding an uncatchable fatal. A <close> handler calls the
// host, and the host registers a library, which fails (the budget is spent, or
// the globals table was replaced). The failure belongs to the registration: it
// is thrown to the callback, but the outer fatal stays latched and the script
// must not go on after it.
//
// 'conversion': the fatal is a host value that cannot cross.
// 'limit': the fatal is the memory limit, hit by a loop.
// $failure 'budget': the budget is filled, then a long name cannot be built
// (only with the conversion fatal: the memory limit leaves no budget to fill).
// $failure 'globals': the globals slot is replaced for the duration.
function attempt(string $fatal, string $failure): void
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: $failure === 'globals' ? new Capabilities(debugMutate: true) : new Capabilities(),
		limits: new Limits(memoryBytes: 8 * 1024 * 1024, cpuSeconds: 20.0, wallClockSeconds: 30.0),
	));
	$seen = 'not called';
	$after = false;
	$sandbox->registerLibrary('host', [
		'register' => function () use ($sandbox, &$seen, $failure): void {
			$name = $failure === 'globals' ? 'late' : str_repeat('n', 2 * 1024 * 1024);
			try {
				$sandbox->registerLibrary($name, ['f' => static fn (): int => 1]);
				$seen = 'registered';
			} catch (Throwable $caught) {
				$seen = basename(str_replace('\\', '/', $caught::class));
			}
		},
		'fatal' => static fn (): object => new stdClass(),
		'after' => function () use (&$after): void { $after = true; },
	]);

	$trigger = $fatal === 'conversion'
		? 'host.fatal()'
		: 'local hoard = {} for i = 1, 1000 do hoard[i] = string.rep("h", 100000 + i) end';
	$source = <<<LUA
		local registry = "$failure" == "globals" and debug.getregistry() or nil
		local globals = registry and registry[2]
		local ok, message = pcall(function()
			local guard <close> = setmetatable({}, {__close = function()
				local fill
				if registry then registry[2] = 5 else fill = string.rep("x", 7 * 1024 * 1024) end
				host.register()
				if registry then registry[2] = globals end
				fill = nil
				error("replaced by the handler", 0)
			end})
			$trigger
		end)
		host.after()
		return "script went on"
		LUA;

	try {
		(void) $sandbox->eval($source);
		$outcome = 'eval returned';
	} catch (Throwable $thrown) {
		$outcome = 'eval threw ' . basename(str_replace('\\', '/', $thrown::class));
	}

	printf("%s/%s: %s, callback saw %s, script ran after the fatal: %s\n", $fatal, $failure,
		$outcome, $seen, var_export($after, true));
	$sandbox->close();
}

attempt('conversion', 'budget');
attempt('conversion', 'globals');
attempt('limit', 'globals');

?>
--EXPECT--
conversion/budget: eval threw ConversionError, callback saw MemoryLimitError, script ran after the fatal: false
conversion/globals: eval threw ConversionError, callback saw RuntimeError, script ran after the fatal: false
limit/globals: eval threw MemoryLimitError, callback saw RuntimeError, script ran after the fatal: false
