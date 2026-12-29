--TEST--
Once the interrupt flag is raised, the collection that PHP's memory pressure asks for at a callback's return or at the call's end starts no finaliser
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Sandbox::interrupt() raises a sticky flag that no clock reports. With PHP's
// memory in the pressure zone the callback that raised it, and the end of the
// call, would collect and so start the script's finaliser. The finaliser's first
// act is to leave a mark in a global; the mark must stay absent, and the host gets
// the interrupt's own class. A host callable given as __gc is the same: the guard that
// stops script code at a function's entry does not stand in front of a C function, so
// the collector itself must not start it.

$kept = [];

while (memory_get_usage(true) < 58 * 1024 * 1024) {
	$kept[] = str_repeat('k', 1024 * 1024);
}

$hostFinalised = 0;

$cases = [
	'control, a host function as the finaliser and no interrupt' => 'marker = false setmetatable({}, {__gc = host.mark})
		for i = 1, 3 do host.noop() end',
	'raised in the last callback of a loop' => 'marker = false setmetatable({}, {__gc = function() marker = true end})
		for i = 1, 3 do host.interrupt() end',
	'raised in the last callback of the call' => 'marker = false setmetatable({}, {__gc = function() marker = true end})
		host.interrupt()',
	'a host function as the finaliser, raised in the last callback of a loop' => 'marker = false setmetatable({}, {__gc = host.mark})
		for i = 1, 3 do host.interrupt() end',
	'a host function as the finaliser, raised in the last callback of the call' => 'marker = false setmetatable({}, {__gc = host.mark})
		host.interrupt()',
];

foreach ($cases as $name => $script) {
	// Each case has a sandbox and a registration of its own. The first collection that
	// memory pressure asks for records a floor on the sandbox, and a later case on the
	// same one would not collect at all, whatever the guards do.
	$hostFinalised = 0;
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 40.0)));
	$sandbox->registerLibrary('host', [
		'mark' => static function (mixed $object) use (&$hostFinalised): void {
			$hostFinalised++;
		},
		'noop' => static function (): void {},
		'interrupt' => static function () use ($sandbox): void {
			$sandbox->interrupt();
		},
	]);

	try {
		(void) $sandbox->eval($script);
		$outcome = 'returned';
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	echo $name, ': ', $outcome, ', finaliser ran: ', json_encode($sandbox->getGlobal('marker')),
		', host finaliser calls: ', $hostFinalised, "\n";
}
?>
--EXPECT--
control, a host function as the finaliser and no interrupt: returned, finaliser ran: false, host finaliser calls: 1
raised in the last callback of a loop: HostAbortError, finaliser ran: false, host finaliser calls: 0
raised in the last callback of the call: HostAbortError, finaliser ran: false, host finaliser calls: 0
a host function as the finaliser, raised in the last callback of a loop: HostAbortError, finaliser ran: false, host finaliser calls: 0
a host function as the finaliser, raised in the last callback of the call: HostAbortError, finaliser ran: false, host finaliser calls: 0
