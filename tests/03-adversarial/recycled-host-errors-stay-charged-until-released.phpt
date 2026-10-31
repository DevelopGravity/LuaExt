--TEST--
Dropping and collecting kept host errors does not hand the budget back while their exceptions are still queued
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A script keeps one error, drops it and collects, over and over. The exception
// object of each dropped error stays alive in the deferred-release queue until
// the outermost call returns, so its retention charge must stay held until
// then. Releasing the charge at collection time gave the budget back every
// round: the queue grew without bound (hundreds of MB under a 4 MiB sandbox).

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'fail' => static function (string $payload): never {
		throw new RuntimeError('rejected: ' . $payload);
	},
]);

memory_reset_peak_usage();
$before = memory_get_usage();

$outcome = 'returned';

try {
	(void) $sandbox->eval(
		'local payload = string.rep("x", 1048576) '
		. 'for round = 1, 100 do '
		. 'local ok, err = pcall(host.fail, payload) err = nil collectgarbage() end return 1',
		'=recycle'
	);
} catch (Throwable $throwable) {
	$outcome = 'raised';
}

printf("peak growth under 48 MiB: %s\n", var_export(memory_get_peak_usage() - $before < 48 * 1024 * 1024, true));

// Once the call has ended the queue is drained; collecting leaves the budget whole.
(void) $sandbox->eval('collectgarbage() return 1');
printf("budget returned: %s\n", var_export($sandbox->stats()->memoryBytes < 1024 * 1024, true));

?>
--EXPECT--
peak growth under 48 MiB: true
budget returned: true
