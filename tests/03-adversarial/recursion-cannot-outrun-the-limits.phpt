--TEST--
Recursion that never closes a loop cannot outrun the CPU limit, the wall-clock limit or an interrupt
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

// Set by CI's valgrind leg only. Every row must stop within a wall-clock bound after
// its limit is reached, and unwinding the recursion under memcheck alone can outlast
// that bound.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: this runner cannot measure thread CPU meaningfully";
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The interpreter checks the interrupt flag at backward jumps, 'for' back edges
 * and tail calls, and at the entry of every call. A script can only run forever
 * by returning somewhere it has already been, which exponential recursion does
 * not do: 'fib' has no loop and no tail call, so the only check left is the
 * call-entry one. Without it, the flag is read only when the call returns, and
 * the breach is reported only then (3.9 s under a 0.1 s limit for fib(40);
 * fib(45) takes ~40 s).
 *
 * "stopped" is the message the interrupt path raises. Without the call-entry
 * check, the same class is raised with "reached the end of the call", after the
 * work is done. "quick" is the second, independent witness: fib(39) takes ~2.4 s
 * unstopped.
 */

const FIB = 'local function fib(n) if n < 2 then return n end return fib(n - 1) + fib(n - 2) end ';
const QUICK_SECONDS = 1.5;

function verdict(Sandbox $sandbox, string $script): string
{
	$start = microtime(true);

	try {
		(void) $sandbox->eval($script, '=recursion');

		return 'NOT STOPPED';
	} catch (CpuLimitError|WallClockLimitError|HostAbortError $error) {
		return sprintf(
			'%s stopped=%s quick=%s',
			(new ReflectionClass($error))->getShortName(),
			var_export(str_contains($error->getMessage(), 'and was stopped'), true),
			var_export(microtime(true) - $start < QUICK_SECONDS, true),
		);
	}
}

// 1. CPU limit. The wall limit is generous so only the CPU budget can fire.
$cpu = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(cpuSeconds: 0.1, wallClockSeconds: 5.0),
));
echo 'cpu: ', verdict($cpu, FIB . 'local result = fib(39) return result'), "\n";
$cpu->close();

// 2. Wall-clock limit alone.
$wall = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(cpuSeconds: null, wallClockSeconds: 0.1),
));
echo 'wall: ', verdict($wall, FIB . 'local result = fib(39) return result'), "\n";
$wall->close();

// 3. Sandbox::interrupt(), asked from a host callback. 'reached' counts how
// many times the script got PAST the recursion: an interrupt that is only
// noticed once the work is done would still raise, so the class alone proves
// nothing. (The host call's own return also reads the flag, so this case guards
// the contract rather than failing without the call-entry check.)
$reached = 0;
$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(cpuSeconds: 5.0, wallClockSeconds: 5.0),
));
$sandbox->registerLibrary('host', [
	'abort' => static function () use ($sandbox): void {
		$sandbox->interrupt();
	},
	'reached' => static function () use (&$reached): void {
		$reached++;
	},
]);

echo 'interrupt: ', verdict($sandbox, FIB . 'host.abort() local result = fib(39) host.reached() return result'), "\n";
echo 'interrupt reached=', $reached, "\n";

// 4. The raise happens with the stack far above the caller's frame: 'r' passes
// its 100 varargs on to both recursive calls, so each call is built with 'top'
// well past the caller's 'ci->top'. The error value has to be built in space
// the call made sure of first. The wall limit is the asynchronous source here
// because a host callback's own return would notice an interrupt first.
$variadic = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(cpuSeconds: null, wallClockSeconds: 0.1),
));
echo 'variadic: ', verdict($variadic, <<<'LUA'
	local values = {}
	for i = 1, 100 do values[i] = i end
	local function r(n, ...)
		if n < 2 then return 0 end
		return r(n - 1, ...) + r(n - 2, ...)
	end
	local result = r(32, table.unpack(values))
	return result
LUA), "\n";
$variadic->close();

// 5. An interrupt raised where no host return can deliver it, then reused. A VFS
// backend's exists() asks for the interrupt; io.open() reports it only after
// the callback returns, so the flag is still set when io.open's own return has
// been consumed by the script's next call. The next Lua call is a recursive
// one with 100 spread varargs, so the call-entry check (not a host return) is
// what raises, with 'top' far above the caller's frame. Nothing may run past
// it ('reached' stays 0), and the same sandbox must then run a script normally.
final class InterruptingFileSystem implements FileSystem
{
	public ?Sandbox $sandbox = null;

	public function exists(string $path): bool
	{
		$this->sandbox?->interrupt();

		return false;
	}

	public function stat(string $path): ?FileStat
	{
		return null;
	}

	public function read(string $path): string
	{
		return '';
	}

	public function write(string $path, string $contents): void {}

	public function delete(string $path): void {}

	public function rename(string $from, string $to): void {}

	public function list(string $path): array
	{
		return [];
	}
}

$filesystem = new InterruptingFileSystem();
$reused = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: $filesystem,
	limits: (new Limits())->with(cpuSeconds: 5.0, wallClockSeconds: 5.0),
));
$filesystem->sandbox = $reused;
$reachedAfterVfs = 0;
$reused->registerLibrary('host', [
	'reached' => static function () use (&$reachedAfterVfs): void {
		$reachedAfterVfs++;
	},
]);

echo 'reused: ', verdict($reused, <<<'LUA'
	local values = {}
	for i = 1, 100 do values[i] = i end
	io.open("/trip", "r")
	local function r(n, ...)
		if n < 2 then return n end
		return r(n - 1, ...) + r(n - 2, ...)
	end
	local result = r(32, table.unpack(values))
	host.reached()
	return result
LUA), "\n";
echo 'reused reached=', $reachedAfterVfs, "\n";

// An interrupt is not a limit: the unwind from the call-entry raise must have
// left this very state consistent, so it still runs a recursive script.
var_dump($reused->eval('local function f(n) if n < 2 then return n end return f(n-1) + f(n-2) end return f(20)', '=after'));
$reused->close();

// The host-callback interrupt sandbox from case 3 is reusable too.
var_dump($sandbox->eval('return "still alive"', '=after'));

$sandbox->close();

?>
--EXPECT--
cpu: CpuLimitError stopped=true quick=true
wall: WallClockLimitError stopped=true quick=true
interrupt: HostAbortError stopped=true quick=true
interrupt reached=0
variadic: WallClockLimitError stopped=true quick=true
reused: HostAbortError stopped=true quick=true
reused reached=0
array(1) {
  [0]=>
  int(6765)
}
array(1) {
  [0]=>
  string(11) "still alive"
}
