--TEST--
With PHP's memory in the pressure zone and nothing to release, callbacks do not each pay a full collection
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

// The host holds enough memory that PHP is inside the zone where a callback's
// window collects, and the script's callbacks release nothing. A finaliser that
// arms itself again counts the full collections: one per window would be thousands.

$kept = [];

while (memory_get_usage(true) < 58 * 1024 * 1024) {
	$kept[] = str_repeat(chr(65 + count($kept) % 26), 1024 * 1024);
}

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 60.0,
	wallClockSeconds: 90.0,
	memoryBytes: null,
)));
$sandbox->registerLibrary('host', ['noop' => static fn(): int => 1]);

$cycles = $sandbox->eval('cycles = 0 local mt = {}
	mt.__gc = function() cycles = cycles + 1 setmetatable({}, mt) end
	setmetatable({}, mt)
	local f = host.noop
	for i = 1, 5000 do f() end
	return cycles')[0];

echo 'full collections for 5000 callbacks: ', $cycles < 20 ? 'few' : "many ($cycles)", "\n";
echo 'kept: ', count($kept), "\n";
?>
--EXPECTF--
full collections for 5000 callbacks: few
kept: %d
