--TEST--
A CPU breach while the parser works on a script-side load() cannot be swallowed by pcall, xpcall or a close handler
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}

// Set by CI's valgrind leg only. The --INI-- ceiling is what ends this test if the
// limit under test ever stops working, and memcheck slows the healthy run until it
// reaches that same ceiling.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: too slow under memcheck to finish inside its CPU ceiling";
}
?>
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The lexer's interrupt check meets the fatal latch. The breach is raised from
 * inside the parser, under a protected boundary the script owns (the load() call
 * is itself protected, and so is every pcall around it). It must stay fatal there:
 * the script must never reach the code after the protected call. The interrupt
 * flag is sticky, so the end-of-call check would turn a swallowed breach into a
 * CpuLimitError anyway; the exception alone cannot tell the two apart. Each case
 * therefore sets the global "reached" after its protected call and the host
 * asserts it stayed unset. No timing assertion: the harness timeout is the net
 * for a regression that lets the parse finish.
 */

$source = 'local a = 1 return a' . str_repeat(' and a', 150000);

$cases = [
	'pcall(load)' => 'local ok, message = pcall(load, source) reached = true return "swallowed", ok',
	'pcall(function)' => 'local ok = pcall(function() return load(source) end) reached = true return "swallowed", ok',
	'xpcall' => 'local ok = xpcall(load, function() return "handled" end, source) reached = true return "swallowed", ok',
	'close handler' => 'local ok = pcall(function() local guard <close> = setmetatable({}, {__close = function() error("REPLACED", 0) end}) load(source) end) reached = true return "swallowed", ok',
	'handler loads' => 'local ok = pcall(function() local guard <close> = setmetatable({}, {__close = function() load(source) end}) end) reached = true return "swallowed", ok',
];

foreach ($cases as $label => $code) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(compileAtRuntime: true),
		limits: (new Limits())->with(cpuSeconds: 0.1, wallClockSeconds: 5.0),
	));
	$sandbox->setGlobal('source', $source);

	try {
		printf("%-16s => RETURNED %s\n", $label, json_encode($sandbox->eval($code, '=attack')));
	} catch (Throwable $error) {
		printf("%-16s => %s\n", $label, substr($error::class, (int) strrpos($error::class, '\\') + 1));
	}

	printf("%-16s reached: %s\n", $label, json_encode($sandbox->getGlobal('reached')));

	$sandbox->close();
}

?>
--EXPECT--
pcall(load)      => CpuLimitError
pcall(load)      reached: null
pcall(function)  => CpuLimitError
pcall(function)  reached: null
xpcall           => CpuLimitError
xpcall           reached: null
close handler    => CpuLimitError
close handler    reached: null
handler loads    => CpuLimitError
handler loads    reached: null
