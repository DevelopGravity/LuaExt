--TEST--
A fatal host exception stashed through a <close> handler pins no host object and costs only its charged message
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
memory_limit=512M
zend.exception_ignore_args=0
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A fatal host exception was kept on the error value with no charge, and a
// <close> handler is handed that value: `stash[#stash + 1] = e` kept one
// exception, its 1 MiB message and the 1 MiB argument its trace pins alive per
// failed call, behind a userdata of about 100 bytes. 20 calls under a 4 MB limit
// grew PHP's memory by 38 MB. The latch already holds the object for delivery,
// so the error value keeps only its capped message, and that is charged.

const CALLS = 40;
const LIMIT = 4 * 1024 * 1024;

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 5.0,
	wallClockSeconds: 10.0,
	memoryBytes: LIMIT,
)));

$first = null;
$sandbox->registerLibrary('host', [
	'fail' => static function (string $payload) use (&$first): never {
		$exception = new InvalidArgumentException('bad value: ' . $payload);
		$first ??= WeakReference::create($exception);

		throw $exception;
	},
]);

(void) $sandbox->eval(<<<'LUA'
	stash = {}
	payload = string.rep("x", 1024 * 1024)
	function run()
		local keep <close> = setmetatable({}, {__close = function(_, e) stash[#stash + 1] = e end})
		host.fail(payload)
	end
LUA, '=setup');

$before = memory_get_usage();
$chargedBefore = $sandbox->stats()->memoryBytes;
$thrown = 0;

for ($call = 0; $call < CALLS; $call++) {
	try {
		(void) $sandbox->call('run');
	} catch (InvalidArgumentException $exception) {
		$thrown++;
		unset($exception);
	}
}

gc_collect_cycles();
$growth = memory_get_usage() - $before;
$charged = $sandbox->stats()->memoryBytes;

printf("every call raised the host's own class: %s\n", var_export($thrown === CALLS, true));
printf("the stash holds every error value: %s\n", var_export($sandbox->eval('return #stash')[0] === CALLS, true));
printf("PHP memory growth under 4 MiB: %s\n", var_export($growth < 4 * 1024 * 1024, true));
printf("the first exception is released: %s\n", var_export($first->get() === null, true));
// Each stashed value still holds a persistent message (capped at 8 KiB): that is
// charged. Asserted as growth across the loop, since the payload alone already
// sits above any absolute floor.
$chargedGrowth = $charged - $chargedBefore;
printf("the stashed messages are charged: %s\n", var_export($chargedGrowth >= CALLS * 8 * 1024 && $charged < LIMIT, true));

?>
--EXPECT--
every call raised the host's own class: true
the stash holds every error value: true
PHP memory growth under 4 MiB: true
the first exception is released: true
the stashed messages are charged: true
