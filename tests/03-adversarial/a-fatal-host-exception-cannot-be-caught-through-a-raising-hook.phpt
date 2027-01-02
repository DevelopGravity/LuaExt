--TEST--
A fatal host exception ends the call even when a debug hook raises on every call and return event around it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A script with debugHooks can raise an error from a call or return hook, at any
// event it chooses. One of those events is the step that makes the error value for
// a host exception that is not the script's to catch; the hook error can make that
// step fail. The script's pcall must not be able to catch the failure and carry on:
// the fatal is recorded before anything the script can touch runs again.
$continued = 0;
$reached = 0;
$runs = 0;

$called = 0;

for ($target = 1; $target <= 16; $target++) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugHooks: true),
		limits: new Limits(cpuSeconds: null, wallClockSeconds: null),
	));
	$sandbox->registerLibrary('host', [
		'fatal' => static function () use (&$called): never {
			$called++;
			throw new LogicException('the host failed');
		},
	]);
	$sandbox->setGlobal('spun', 0);
	$before = $called;
	$spun = 0;

	try {
		(void) $sandbox->eval(<<<LUA
			local fatal = host.fatal
			local seen, armed = 0, false
			debug.sethook(function()
				if armed then
					seen = seen + 1
					if seen == $target then error("hook") end
				end
			end, "cr")
			armed = true
			local ok, err = pcall(fatal)
			armed = false
			debug.sethook()
			for i = 1, 1000 do spun = spun + 1 end
			LUA);
	} catch (Throwable) {
	}

	$runs++;
	$reached += $called - $before;

	try {
		$spun = $sandbox->getGlobal('spun');
	} catch (Throwable) {
		// The hook is still set and raises on the call that reads: it did not get further.
	}

	if ($called > $before && $spun > 0) {
		$continued++;
	}

	$sandbox->close();
}

printf("runs: %d\n", $runs);
printf("the fatal callback was reached in some of them: %s\n", var_export($reached > 0, true));
printf("runs in which the script went on after the fatal: %d\n", $continued);

?>
--EXPECT--
runs: 16
the fatal callback was reached in some of them: true
runs in which the script went on after the fatal: 0
