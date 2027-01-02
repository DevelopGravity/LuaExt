--TEST--
A script that spends its CPU in many short stretches between host crossings is stopped at about its budget, whichever crossing it uses
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] !== LimitSupport::Enforced) {
	echo "skip needs a CPU limit that is enforced to the budget, not degraded";
}
?>
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

/*
 * Every crossing closes the script's CPU segment on the way out and reopens it on
 * the way back, and the two moments share clock readings with the span that times
 * the crossing. If a reading ever sat on the wrong side of the host's work, the
 * script's stretches between crossings would stop adding up: a budget spent in
 * thousands of short pieces would stretch to several times its size, or the host's
 * own time would be billed to the script.
 *
 * The script alternates a short stretch of Lua with a crossing that does nothing,
 * so what the crossings cost the host is a small share of the process's CPU, and
 * what the script is billed must come to a large share of it. The process's CPU is read
 * with getrusage(), which does not depend on anything under test.
 *
 * Where host time is billed, only the watchdog stops the script, and on a busy
 * machine it has been seen 0.15 s late. That is an amount of time, not a share of
 * the budget, so the bound on what is billed adds one.
 */

const BUDGET_SECONDS = 0.25;
const WATCHDOG_LATE_SECONDS = 0.5;

function processCpuSeconds(): float
{
	$usage = getrusage();

	return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
		+ $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
}

final class NothingFileSystem implements RangedFileSystem
{
	public int $calls = 0;

	public function exists(string $path): bool { $this->calls++; return true; }
	public function stat(string $path): ?FileStat { $this->calls++; return new FileStat(1, 0); }
	public function read(string $path): string { $this->calls++; return 'x'; }
	public function write(string $path, string $contents): void { $this->calls++; }
	public function delete(string $path): void { $this->calls++; }
	public function rename(string $from, string $to): void { $this->calls++; }
	public function list(string $path): array { $this->calls++; return []; }
	public function readRange(string $path, int $offset, int $length): string { $this->calls++; return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void { $this->calls++; }
	public function truncate(string $path, int $size): void { $this->calls++; }
}

$crossings = 0;
$filesystem = new NothingFileSystem();

$build = static function (bool $billHostTime) use (&$crossings, $filesystem): Sandbox {
	$limits = new Limits(cpuSeconds: BUDGET_SECONDS, wallClockSeconds: 55.0, outputBytes: 0, billHostTime: $billHostTime);

	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true),
		limits: $limits,
		filesystem: $filesystem,
		vfsQuota: new VfsQuota(maxOperations: 100_000_000),
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr) use (&$crossings): void {
			$crossings++;
		},
	));

	$sandbox->registerLibrary('host', ['nothing' => static function () use (&$crossings): int {
		$crossings++;

		return 1;
	}]);

	return $sandbox;
};

$stretch = 'local sum = 0 for step = 1, 600 do sum = sum + step end';

$scripts = [
	'function callback' => "while true do $stretch host.nothing() end",
	'output callback' => "while true do $stretch print('x') end",
	'file system' => "while true do $stretch local handle = io.open('/f', 'r') handle:close() end",
];

foreach ([false, true] as $billHostTime) {
	foreach ($scripts as $label => $script) {
		$crossings = 0;
		$filesystem->calls = 0;
		$sandbox = $build($billHostTime);

		$before = processCpuSeconds();

		try {
			(void) $sandbox->eval($script, '=stretches');
			$outcome = 'completed';
		} catch (CpuLimitError) {
			$outcome = 'CpuLimitError';
		}

		$spent = processCpuSeconds() - $before;
		$billed = $sandbox->stats()->cpuSeconds;
		$crossed = $crossings + $filesystem->calls;
		$sandbox->close();

		printf(
			"%-8s %-17s %s, many crossings: %s, billed at least the budget: %s, billed little more than that: %s, billed a large share of the process's CPU: %s, process spent under 4x: %s\n",
			$billHostTime ? 'billed' : 'unbilled',
			$label,
			$outcome,
			$crossed > 1000 ? 'yes' : "no ($crossed)",
			$billed >= BUDGET_SECONDS ? 'yes' : sprintf('no (%.3f)', $billed),
			$billed <= BUDGET_SECONDS + WATCHDOG_LATE_SECONDS ? 'yes' : sprintf('no (%.3f)', $billed),
			$billed >= $spent * 0.4 ? 'yes' : sprintf('no (%.3f of %.3f)', $billed, $spent),
			$spent <= BUDGET_SECONDS * 4 ? 'yes' : sprintf('no (%.3f)', $spent),
		);
	}
}

?>
--EXPECT--
unbilled function callback CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
unbilled output callback   CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
unbilled file system       CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
billed   function callback CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
billed   output callback   CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
billed   file system       CpuLimitError, many crossings: yes, billed at least the budget: yes, billed little more than that: yes, billed a large share of the process's CPU: yes, process spent under 4x: yes
