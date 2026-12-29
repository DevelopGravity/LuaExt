--TEST--
A finaliser cannot replace a fatal raised near the memory limit with one of its own
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The heap is filled to fifteen sixteenths of its limit, a table with a __gc is
// left waiting, and a withheld feature or the output limit then raises a fatal
// inside pcall. Making room for that fatal's error value must not run the
// finaliser: it would run after the breach and before the fatal is latched, and
// whatever fatal it raised would be the one the host saw. The time limits are far
// above what the fill takes, so a slow build ends in the fatal being tested and not
// in a limit of its own.

$finalisers = [
	'calls the host' => 'ran("finaliser") ',
	'raises a host fatal' => 'host.boom() ',
	'raises another feature fatal' => 'load("return 1") ',
	'spins' => 'while true do end ',
];
$fatals = [
	'feature' => 'string.dump(f0)',
	'output limit' => 'io.write(big)',
];

foreach ($fatals as $fatalName => $fatal) {
	foreach ($finalisers as $finaliserName => $finaliser) {
		$ran = [];
		$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 5.0, wallClockSeconds: 30.0, memoryBytes: 2 << 20, outputBytes: 100)));
		$sandbox->registerLibrary('host', [
			'boom' => static fn() => throw new LogicException('from the finaliser'),
		]);
		$sandbox->setGlobal('ran', $sandbox->wrapCallable(static function (string $what) use (&$ran): void {
			$ran[] = $what;
		}));
		$sandbox->setGlobal('ledger', $sandbox->wrapCallable(static fn(): int => $sandbox->stats()->memoryBytes));

		try {
			(void) $sandbox->eval('
				local keep = {}
				local count = 0
				while ledger() < (2 << 20) * 15 // 16 do
					count = count + 1
					keep[count] = string.rep("k", 4000) .. count
				end
				local f0 = function() end
				local big = string.rep("o", 3000)
				setmetatable({}, {__gc = function() ' . $finaliser . 'end})
				pcall(function() ' . $fatal . ' end)
				ran("script went on")');
			$outcome = 'RETURNED';
		} catch (Throwable $error) {
			$outcome = (new ReflectionClass($error))->getShortName();
		}

		echo "$fatalName / $finaliserName: $outcome, ran [", implode(', ', $ran), "]\n";
	}
}
?>
--EXPECT--
feature / calls the host: FeatureNotGrantedError, ran []
feature / raises a host fatal: FeatureNotGrantedError, ran []
feature / raises another feature fatal: FeatureNotGrantedError, ran []
feature / spins: FeatureNotGrantedError, ran []
output limit / calls the host: OutputLimitError, ran []
output limit / raises a host fatal: OutputLimitError, ran []
output limit / raises another feature fatal: OutputLimitError, ran []
output limit / spins: OutputLimitError, ran []
