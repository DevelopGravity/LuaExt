--TEST--
With billHostTime on, a finaliser's memory refusal is not swallowed by a callback's setGlobal() or wrapCallable()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * With billHostTime: true nothing is parked across a callback, so the host work
 * inside it (a collector step per allocation) used to run the outer script's
 * finaliser there. The finaliser's MemoryLimitError was delivered to the host
 * helper, caught by the callback, and the outer call carried on. Finalisers now
 * wait for the callback to return, and the refusal fails the outer call.
 */
foreach (['wrap', 'setGlobal'] as $helper) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 10.0,
		wallClockSeconds: 20.0,
		memoryBytes: 2 * 1024 * 1024,
		billHostTime: true,
	)));

	$caughtInsideCallback = 'nothing';

	$sandbox->registerLibrary('host', [
		'work' => static function () use ($sandbox, &$caughtInsideCallback, $helper): string {
			try {
				for ($i = 0; $i < 2000; $i++) {
					if ($helper === 'wrap') {
						(void) $sandbox->wrapCallable(static fn (): int => 1);
					} else {
						$sandbox->setGlobal('scratch' . ($i % 50), str_repeat('y', 512));
					}
				}
			} catch (Throwable $error) {
				$caughtInsideCallback = (new ReflectionClass($error))->getShortName();
			}

			return 'host done';
		},
	]);

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "finaliser ran"
				local t = {}
				for i = 1, 1e7 do t[i] = i end
				probe = "finaliser finished"
			end})
			local note = host.work()
			collectgarbage()
			return "SCRIPT CONTINUED: " .. note
		LUA, '=probe');
		printf("%s: eval returned %s\n", $helper, var_export($result[0], true));
	} catch (Throwable $error) {
		printf("%s: eval threw %s\n", $helper, (new ReflectionClass($error))->getShortName());
	}

	printf("%s: helper caught inside the callback: %s\n", $helper, $caughtInsideCallback);
	$sandbox->close();
}
?>
--EXPECT--
wrap: eval threw MemoryLimitError
wrap: helper caught inside the callback: nothing
setGlobal: eval threw MemoryLimitError
setGlobal: helper caught inside the callback: nothing
