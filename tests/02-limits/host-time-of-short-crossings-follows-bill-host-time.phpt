--TEST--
The host time of many short crossings is billed with Limits::$billHostTime and not without, for each kind of crossing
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
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

/*
 * A crossing is paused on the way out and reopened on the way back, and both
 * moments share a clock reading with the span that times the crossing. A reading
 * on the wrong side of the host's work makes that work the script's: a thousand
 * short crossings would then bill the sum of the host's time to a script that did
 * nothing, with billHostTime off; or, with it on, would not.
 *
 * Every crossing here sleeps for a short, fixed time and the script does almost
 * nothing between them, so the wall clock the script is billed is either close to
 * nothing (host time unbilled) or close to all of the host's time (billed). The
 * bounds are ratios with a wide margin, not microseconds.
 */

const CROSSINGS = 60;
const NAP_MICROSECONDS = 3000;

/** Spend the same wall time on every crossing, whatever the machine is doing. */
function nap(): void
{
	usleep(NAP_MICROSECONDS);
}

final class NappingFileSystem implements RangedFileSystem
{
	public function exists(string $path): bool { nap(); return true; }
	public function stat(string $path): ?FileStat { nap(); return new FileStat(1, 0); }
	public function read(string $path): string { nap(); return 'x'; }
	public function write(string $path, string $contents): void { nap(); }
	public function delete(string $path): void { nap(); }
	public function rename(string $from, string $to): void { nap(); }
	public function list(string $path): array { nap(); return []; }
	public function readRange(string $path, int $offset, int $length): string { nap(); return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void { nap(); }
	public function truncate(string $path, int $size): void { nap(); }
}

final class NappingResolver implements ModuleResolver
{
	public function resolve(string $name, string $requestedBy): ?ModuleSource
	{
		nap();

		return new ModuleSource('return 1', '=' . $name);
	}
}

$scripts = [
	'function callback' => [
		'for step = 1, ' . CROSSINGS . ' do host.nap() end',
		'phpWallClockSeconds',
	],
	'output callback' => [
		'for step = 1, ' . CROSSINGS . " do print('x') end",
		'phpWallClockSeconds',
	],
	'module resolver' => [
		'for step = 1, ' . CROSSINGS . ' do require("m" .. step) end',
		'phpWallClockSeconds',
	],
	'file system' => [
		'for step = 1, ' . CROSSINGS . " do local handle = io.open('/f', 'r') handle:close() end",
		'vfsWallClockSeconds',
	],
];

$build = static function (bool $billHostTime, bool $withFileSystem): Sandbox {
	// The module resolver is only asked when no file system answers first.
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: $withFileSystem, require: !$withFileSystem),
		limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 50.0, outputBytes: 0, billHostTime: $billHostTime),
		filesystem: new NappingFileSystem(),
		vfsQuota: new VfsQuota(billWallTime: $billHostTime),
		moduleResolver: new NappingResolver(),
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr): void {
			nap();
		},
	));

	$sandbox->registerLibrary('host', ['nap' => static function (): int {
		nap();

		return 1;
	}]);

	return $sandbox;
};

foreach ([false, true] as $billHostTime) {
	foreach ($scripts as $label => [$script, $hostTimeStat]) {
		$sandbox = $build($billHostTime, $hostTimeStat === 'vfsWallClockSeconds');
		(void) $sandbox->eval($script, '=naps');
		$stats = $sandbox->stats();
		$hostSeconds = $stats->$hostTimeStat;
		$billedSeconds = $stats->wallClockSeconds;
		$sandbox->close();

		$minimum = CROSSINGS * NAP_MICROSECONDS / 1e6 * 0.8;

		printf(
			"%-8s %-17s host time measured: %s, billed %s\n",
			$billHostTime ? 'billed' : 'unbilled',
			$label,
			$hostSeconds >= $minimum ? 'yes' : sprintf('no (%.4f)', $hostSeconds),
			$billHostTime
				? ($billedSeconds >= $hostSeconds * 0.9 ? 'all of it' : sprintf('too little (%.4f of %.4f)', $billedSeconds, $hostSeconds))
				: ($billedSeconds <= $hostSeconds * 0.5 ? 'none of it' : sprintf('too much (%.4f of %.4f)', $billedSeconds, $hostSeconds)),
		);
	}
}

?>
--EXPECT--
unbilled function callback host time measured: yes, billed none of it
unbilled output callback   host time measured: yes, billed none of it
unbilled module resolver   host time measured: yes, billed none of it
unbilled file system       host time measured: yes, billed none of it
billed   function callback host time measured: yes, billed all of it
billed   output callback   host time measured: yes, billed all of it
billed   module resolver   host time measured: yes, billed all of it
billed   file system       host time measured: yes, billed all of it
