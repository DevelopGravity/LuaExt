--TEST--
Recursion through pcall, a coroutine, a metamethod or a finaliser cannot outrun the CPU limit
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// Same shape as finalizer-cannot-outlive-limit.phpt: every case runs a recursion
// that takes seconds when nothing stops it, so a build that cannot enforce the
// CPU limit at all would only waste the time.
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}

// Set by CI's valgrind leg only. Every case asserts the CPU limit stops the
// recursion within QUICK_SECONDS of wall time; under memcheck the 20-50x slowdown
// makes even a prompt stop take longer than that, and wall time no longer tracks
// the thread CPU clock the limit is measured against.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: this runner cannot measure thread CPU meaningfully";
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * Every C-to-Lua boundary re-enters the interpreter through luaD_call, so the
 * call-entry check covers them all; these cases pin that. The first five have
 * no loop in a frame, so only the call-entry check stops them. The last two
 * ('gsub', 'sort') are stopped by the loop checks in the string and table
 * libraries; they are here so a future refactor of those cannot let them run on
 * unstopped.
 *
 * Each case gets its own sandbox because the CPU budget is a lifetime budget.
 * Sizes are chosen so an unstopped run takes ~1 s: long enough to be told from
 * a stop, short enough that the whole file stays inside the suite's timeout.
 */

const FIB = 'local function fib(n) if n < 2 then return n end return fib(n - 1) + fib(n - 2) end ';
const QUICK_SECONDS = 0.6;

$cases = [
	'pcall' => 'local function f(n) if n < 2 then return n end '
		. 'local _, a = pcall(f, n - 1) local _, b = pcall(f, n - 2) return a + b end '
		. 'local result = f(31) return result',
	'index' => 'local meta = {} meta.__index = function(t, k) if k < 2 then return k end return t[k - 1] + t[k - 2] end '
		. 'local result = setmetatable({}, meta)[36] return result',
	'coroutine' => FIB . 'local result = coroutine.wrap(function() return fib(37) + 0 end)() return result',
	// A fatal raised inside pcall must pass through it, not be caught by it.
	'swallow' => FIB . 'local ok = pcall(fib, 37) return "swallowed"',
	// Lua turns an error in a finaliser into a warning; the flag is sticky.
	'finalizer' => FIB . 'setmetatable({}, {__gc = function() local result = fib(37) end}) collectgarbage() return 1',
	'gsub' => 'local function f(n) if n < 2 then return 1 end local count = 0 '
		. 'local _ = ("x"):gsub("x", function() count = count + f(n - 1) + f(n - 2) return "y" end) return count end '
		. 'local result = f(32) return result',
	'sort' => 'local function f(n) if n < 2 then return n end local count = 0 '
		. 'table.sort({1, 2, 3}, function(a, b) count = count + f(n - 1) return a < b end) return count + 1 end '
		. 'local result = f(18) return result',
];

foreach ($cases as $label => $script) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 0.1, wallClockSeconds: 5.0),
	));
	$start = microtime(true);

	try {
		(void) $sandbox->eval($script, '=' . $label);
		$outcome = 'NOT STOPPED';
	} catch (CpuLimitError) {
		$outcome = microtime(true) - $start < QUICK_SECONDS ? 'stopped quickly' : 'stopped LATE';
	}

	printf("%s: %s\n", $label, $outcome);
	$sandbox->close();
}

?>
--EXPECT--
pcall: stopped quickly
index: stopped quickly
coroutine: stopped quickly
swallow: stopped quickly
finalizer: stopped quickly
gsub: stopped quickly
sort: stopped quickly
