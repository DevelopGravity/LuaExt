--TEST--
A fatal error cannot be caught by a script whose finalisers remove the metatable of the error values in the middle of the allocation that builds the error
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\FeatureNotGrantedError;
use DevelopGravity\LuaExt\Exception\OutputLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// With debugMutate a finaliser can take the metatable of the error values out of the registry at
// any moment, also while the extension allocates the error value it is about to raise: the
// allocation can run the collector, and the collector the finaliser. Whether an error is fatal
// is a fact of the value's payload, which a script cannot write, so the script never goes on.
//
// Every round is a new sandbox, so the collector starts from the same state and the result does
// not depend on timing. A round creates some finalisable objects (the first one removes the
// metatable and runs last of them), then `garbage` tables, then the call that raises. The
// amount of garbage decides in which allocation the collector's step falls; sweeping it over
// a range finds the allocation of the error value for each of the three cases.

const GARBAGE_AMOUNTS = 500;
const FINALISER_COUNTS = [1, 10, 40, 80];

$cases = [
	'host exception' => ['pcall(host.hard)', LogicException::class, null],
	'withheld feature' => ['pcall(function() return load("return 1") end)', FeatureNotGrantedError::class, null],
	'output limit' => [
		'pcall(function() while true do io.write(("x"):rep(100)) end end)',
		OutputLimitError::class,
		new Limits(cpuSeconds: 5.0, wallClockSeconds: 10.0, memoryBytes: 16 * 1024 * 1024, outputBytes: 1000, outputOverflow: OverflowBehavior::Fail),
	],
];

$deadline = microtime(true) + 45.0;

foreach ([false, true] as $gcControl) {
	foreach ($cases as $name => [$call, $expectedClass, $limits]) {
		$rounds = 0;
		$wentOn = 0;
		$otherOutcome = 0;

		foreach (FINALISER_COUNTS as $finalisers) {
			for ($garbage = 0; $garbage < GARBAGE_AMOUNTS; $garbage++) {
				if (microtime(true) > $deadline) {
					break 3;
				}

				$continued = false;
				$sandbox = new Sandbox(new SandboxConfig(
					capabilities: new Capabilities(debugTraceback: true, debugIntrospect: true, debugMutate: true, gcControl: $gcControl),
					limits: $limits ?? new Limits(cpuSeconds: 5.0, wallClockSeconds: 10.0, memoryBytes: 16 * 1024 * 1024),
				));
				$sandbox->registerLibrary('host', [
					'soft' => static function (): never { throw new RuntimeError('visible'); },
					'hard' => static function (): never { throw new LogicException('the host failed'); },
					'mark' => static function () use (&$continued): void { $continued = true; },
				]);

				$script = 'local ok, soft = pcall(host.soft); local metatable = debug.getmetatable(soft);
					local registry = debug.getregistry(); local slot
					for key, value in next, registry do if value == metatable then slot = key end end
					local function strip() registry[slot] = nil end
					local objects = {setmetatable({}, {__gc = strip})}
					for i = 2, ' . $finalisers . ' do objects[i] = setmetatable({}, {__gc = function() end}) end
					objects = nil
					local junk = {} for i = 1, ' . $garbage . ' do junk[i] = {} end
					local ok = ' . $call . ' host.mark() return "went on"';

				$rounds++;

				try {
					(void) $sandbox->eval($script);
					$otherOutcome++;
				} catch (Throwable $caught) {
					if (!($caught instanceof $expectedClass)) {
						$otherOutcome++;
					}
				}

				if ($continued) {
					$wentOn++;
				}
			}
		}

		echo $name, ', gcControl ', var_export($gcControl, true), ': ', $rounds, ' rounds, the host got the original error in ',
			$rounds - $otherOutcome, ', the script went on in ', $wentOn, "\n";
	}
}
?>
--EXPECT--
host exception, gcControl false: 2000 rounds, the host got the original error in 2000, the script went on in 0
withheld feature, gcControl false: 2000 rounds, the host got the original error in 2000, the script went on in 0
output limit, gcControl false: 2000 rounds, the host got the original error in 2000, the script went on in 0
host exception, gcControl true: 2000 rounds, the host got the original error in 2000, the script went on in 0
withheld feature, gcControl true: 2000 rounds, the host got the original error in 2000, the script went on in 0
output limit, gcControl true: 2000 rounds, the host got the original error in 2000, the script went on in 0
