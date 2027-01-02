--TEST--
A fatal host exception ends the call at every nesting depth, through gsub, pcall, __index and sort
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host function throws something that is not a RuntimeError: that is the host
// failing, and it is not the script's to catch. Turning the exception into an
// error value takes one more level of C stack than the callback had, so near the
// C-call limit the step that makes the value can itself fail with "C stack
// overflow". The script's pcall must not be able to catch that and carry on: the
// fatal is recorded before anything the script can touch runs again.
$vias = [
	'gsub' => 'string.gsub("a", "a", function() dive(n - 1) end)',
	'pcall' => 'pcall(function() dive(n - 1) end)',
	'__index' => 'local _ = setmetatable({}, {__index = function() dive(n - 1) end}).x',
	'sort' => 'table.sort({2, 1}, function() dive(n - 1) return false end)',
];

$continued = 0;
$reached = 0;
$runs = 0;

foreach ($vias as $via => $wrap) {
	$called = 0;
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 30.0, maxCallDepth: 1000)));
	$sandbox->registerLibrary('host', [
		'fatal' => static function () use (&$called): never {
			$called++;
			throw new LogicException('the host failed');
		},
	]);

	for ($depth = 1; $depth <= 215; $depth++) {
		$sandbox->setGlobal('spun', 0);
		$before = $called;

		try {
			(void) $sandbox->eval(<<<LUA
				local fatal = host.fatal
				function dive(n)
					if n == 0 then
						local ok, err = pcall(fatal)
						for i = 1, 1000 do spun = spun + 1 end
						return
					end
					$wrap
				end
				pcall(dive, $depth)
				spun = spun + 100000
				LUA);
		} catch (LogicException) {
		} catch (Throwable) {
			// Refused before the callback ran, by a limit of the interpreter.
		}

		$runs++;
		$reached += $called - $before;

		// Only a run in which the host really failed counts: where the interpreter
		// refused the call first, there was no fatal for the script to catch.
		if ($called > $before && $sandbox->getGlobal('spun') > 0) {
			$continued++;
		}
	}

	$sandbox->close();
}

printf("runs: %d\n", $runs);
printf("the fatal callback was reached in most of them: %s\n", var_export($reached > $runs / 2, true));
printf("runs in which the script went on after the fatal: %d\n", $continued);

?>
--EXPECT--
runs: 860
the fatal callback was reached in most of them: true
runs in which the script went on after the fatal: 0
