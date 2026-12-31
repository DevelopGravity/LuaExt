--TEST--
The host-crossing stats add up over many short crossings, count nested crossings once, and never exceed the call that contained them
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * phpWallClockSeconds, phpCpuSeconds and the vfs pair time a crossing from one
 * clock reading to another. Over many short crossings the readings have to line
 * up crossing by crossing: the sum of what the host measured about itself is a
 * floor the stat may not fall below, and the time of the call that contained them
 * is a ceiling it may not rise above.
 */

const CROSSINGS = 200;
const SPIN_NANOSECONDS = 300_000;

$spun = 0;

/** Busy-wait a fixed time and add what it really took to $spun. */
function spin(): void
{
	global $spun;

	$start = hrtime(true);

	while (hrtime(true) - $start < SPIN_NANOSECONDS) {
	}

	$spun += hrtime(true) - $start;
}

final class SpinningFileSystem implements RangedFileSystem
{
	public function exists(string $path): bool { spin(); return true; }
	public function stat(string $path): ?FileStat { spin(); return new FileStat(1, 0); }
	public function read(string $path): string { spin(); return 'x'; }
	public function write(string $path, string $contents): void { spin(); }
	public function delete(string $path): void { spin(); }
	public function rename(string $from, string $to): void { spin(); }
	public function list(string $path): array { spin(); return []; }
	public function readRange(string $path, int $offset, int $length): string { spin(); return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void { spin(); }
	public function truncate(string $path, int $size): void { spin(); }
}

$scripts = [
	'function callback' => ['for step = 1, ' . CROSSINGS . ' do host.spin() end', false],
	'output callback' => ['for step = 1, ' . CROSSINGS . " do print('x') end", false],
	'file system' => ['for step = 1, ' . CROSSINGS . " do local handle = io.open('/f', 'r') handle:close() end", true],
	// Each outer callback crosses again from inside: the inner span is inside the
	// outer one and must not be counted a second time.
	'nested callbacks' => ['for step = 1, ' . CROSSINGS . ' do host.outer() end', false],
];

foreach ($scripts as $label => [$script, $isFileSystem]) {
	$sandbox = null;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: $isFileSystem),
		limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 50.0, outputBytes: 0),
		filesystem: new SpinningFileSystem(),
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr): void {
			spin();
		},
	));
	$sandbox->registerLibrary('host', [
		'spin' => static function (): int {
			spin();

			return 1;
		},
		'outer' => static function () use (&$sandbox): int {
			spin();
			(void) $sandbox->eval('return host.spin()', '=inner');

			return 1;
		},
	]);

	$spun = 0;
	$start = hrtime(true);
	(void) $sandbox->eval($script, '=crossings');
	$elapsed = (hrtime(true) - $start) / 1e9;
	$stats = $sandbox->stats();
	$sandbox->close();

	$wall = $isFileSystem ? $stats->vfsWallClockSeconds : $stats->phpWallClockSeconds;
	$cpu = $isFileSystem ? $stats->vfsCpuSeconds : $stats->phpCpuSeconds;
	$calls = $isFileSystem ? $stats->vfsOperations : $stats->phpCallsOut;
	$spunSeconds = $spun / 1e9;

	printf(
		"%-17s calls %s, wall covers what the host measured: %s, wall within the call: %s, cpu within wall: %s, cpu seen: %s\n",
		$label,
		$calls >= CROSSINGS ? 'counted' : "short ($calls)",
		$wall >= $spunSeconds * 0.99 ? 'yes' : sprintf('no (%.4f of %.4f)', $wall, $spunSeconds),
		$wall <= $elapsed ? 'yes' : sprintf('no (%.4f of %.4f)', $wall, $elapsed),
		// Windows counts thread CPU in ~15.6 ms ticks, so a short span may show a whole tick of it.
		PHP_OS_FAMILY === 'Windows' || $cpu <= $wall * 1.05 + 0.002 ? 'yes' : sprintf('no (%.4f of %.4f)', $cpu, $wall),
		$cpu > 0.0 ? 'yes' : 'no',
	);
}

?>
--EXPECT--
function callback calls counted, wall covers what the host measured: yes, wall within the call: yes, cpu within wall: yes, cpu seen: yes
output callback   calls counted, wall covers what the host measured: yes, wall within the call: yes, cpu within wall: yes, cpu seen: yes
file system       calls counted, wall covers what the host measured: yes, wall within the call: yes, cpu within wall: yes, cpu seen: yes
nested callbacks  calls counted, wall covers what the host measured: yes, wall within the call: yes, cpu within wall: yes, cpu seen: yes
