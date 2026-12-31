--TEST--
A budget already spent when the script crosses into the host stops it as the crossing returns, without waiting for the watchdog
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}
?>
--INI--
max_execution_time=60
luaext.watchdog_resolution_us=1000000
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

/*
 * The watchdog is told not to wake sooner than a second after it was last told
 * of a deadline, so it cannot be what stops the script here: the script spends
 * 0.4 s of a 0.3 s budget in one stretch that no back edge check can stop
 * (the interpreter checks a flag, not a clock), then crosses into the host. The
 * budget is spent, and reopening the segments is the moment that has to see it.
 *
 * `after()` is a Lua function: the interpreter checks the interrupt on entering
 * one, so it never runs if the crossing's return has raised the flag.
 */

final class QuietFileSystem implements RangedFileSystem
{
	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat { return new FileStat(1, 0); }
	public function read(string $path): string { return 'x'; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void {}
	public function truncate(string $path, int $size): void {}
}

$scripts = [
	'function callback' => 'host.nothing()',
	'output callback' => "print('x')",
	'file system' => "local handle = io.open('/f', 'r') handle:close()",
];

foreach ($scripts as $label => $crossing) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: $label === 'file system'),
		limits: new Limits(cpuSeconds: 0.3, wallClockSeconds: 50.0, outputBytes: 0),
		filesystem: new QuietFileSystem(),
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr): void {},
	));
	$sandbox->registerLibrary('host', ['nothing' => static fn (): int => 1]);

	try {
		(void) $sandbox->eval(
			"marker = 'before' local function after() marker = 'after' end while os.clock() < 0.4 do end $crossing after()",
			'=spent',
		);
		$outcome = 'completed';
	} catch (CpuLimitError) {
		$outcome = 'CpuLimitError';
	}

	printf("%-17s %s, marker %s\n", $label, $outcome, $sandbox->getGlobal('marker'));
	$sandbox->close();
}

?>
--EXPECT--
function callback CpuLimitError, marker before
output callback   CpuLimitError, marker before
file system       CpuLimitError, marker before
